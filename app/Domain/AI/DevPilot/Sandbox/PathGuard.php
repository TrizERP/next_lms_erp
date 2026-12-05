<?php

namespace App\Domain\AI\DevPilot\Sandbox;

use App\Domain\AI\DevPilot\DevPilotPolicy;

/**
 * Decides which paths an agent may name. Every path is repo-relative; anything that could leave the repo, reach git's
 * own files, or touch a credential is refused before the filesystem is looked at.
 */
final class PathGuard
{
    private const DEVICE_NAMES = ['con', 'prn', 'aux', 'nul', 'com1', 'com2', 'com3', 'com4', 'lpt1', 'lpt2', 'lpt3'];

    private const SECRET_NAMES = ['.env*', '*.pem', '*.key', '*.p12', '*.pfx', 'id_rsa*', 'id_ed25519*', '*credentials*', '.npmrc', '.netrc', '.htpasswd', '*.kdbx', 'secrets.*', '*.secret'];

    public function __construct(private readonly string $root, private readonly DevPilotPolicy $policy)
    {
    }

    /** The normalized repo-relative path, or a SandboxViolation. */
    public function clean(string $path): string
    {
        $raw = $path;
        if ($path === '' || strlen($path) > 200 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new SandboxViolation('Path is empty, too long or contains control characters.');
        }
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1 || str_contains($path, ':')) {
            throw new SandboxViolation("Absolute or drive-qualified paths are not allowed: {$raw}");
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' || preg_match('/^\.+$/', $segment) === 1 || preg_match('/[. ]$/', $segment) === 1) {
                throw new SandboxViolation("Path segment not allowed: {$raw}");
            }
            if (strtolower($segment) === '.git' || in_array(strtolower(pathinfo($segment, PATHINFO_FILENAME)), self::DEVICE_NAMES, true)) {
                throw new SandboxViolation("Path is reserved: {$raw}");
            }
            $parts[] = $segment;
        }
        if ($parts === []) {
            throw new SandboxViolation('Path names nothing.');
        }

        $clean = implode('/', $parts);
        if ($this->isSecret($clean)) {
            throw new SandboxViolation("Credential files are not available to agents: {$clean}");
        }

        return $clean;
    }

    /** Absolute location of a cleaned path, verified to resolve inside the repo even through symlinks or junctions. */
    public function absolute(string $clean): string
    {
        $abs = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);

        // Resolve the deepest part that exists; whatever it resolves to must still be inside the repo.
        $probe = $abs;
        while (! file_exists($probe) && ! is_link($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                throw new SandboxViolation('Path does not resolve.');
            }
            $probe = $parent;
        }
        $real = realpath($probe);
        if ($real === false || ! $this->inside($real)) {
            throw new SandboxViolation("Path resolves outside the sandbox: {$clean}");
        }
        if (is_link($abs)) {
            throw new SandboxViolation("Links are not followed: {$clean}");
        }

        return $abs;
    }

    public function inside(string $realPath): bool
    {
        $root = rtrim($this->root, '/\\');

        return $realPath === $root || str_starts_with(str_replace('\\', '/', $realPath), str_replace('\\', '/', $root) . '/');
    }

    public function isSecret(string $clean): bool
    {
        foreach (explode('/', $clean) as $segment) {
            foreach (self::SECRET_NAMES as $pattern) {
                if (fnmatch($pattern, strtolower($segment))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A change here needs a person's approval first. */
    public function isSensitive(string $clean): bool
    {
        foreach ($this->policy->sensitivePatterns() as $pattern) {
            if (fnmatch($pattern, $clean) || fnmatch($pattern, strtolower($clean)) || fnmatch($pattern, basename($clean))) {
                return true;
            }
        }

        return false;
    }
}
