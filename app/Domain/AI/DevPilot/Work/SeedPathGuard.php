<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;

/**
 * Decides whether a repository row may name a folder as its seed. The folder must exist and resolve (through any links)
 * inside one of the configured seed roots; the stored value is that resolved path, so a later change to a link cannot
 * move it somewhere else.
 */
final class SeedPathGuard
{
    public function __construct(private readonly DevPilotPolicy $policy)
    {
    }

    public function resolve(string $path): string
    {
        $path = trim($path);
        if ($path === '' || strlen($path) > 500 || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw WorkException::invalid('The seed path is empty, too long or contains control characters.');
        }

        $real = realpath($path);
        if ($real === false && ! $this->isAbsolute($path)) {
            $real = realpath(base_path($path));
        }
        if ($real === false || ! is_dir($real)) {
            throw WorkException::invalid('The seed path is not a folder on this server.');
        }

        foreach (array_merge($this->policy->seedRoots(), [$this->policy->seedBuildRoot()]) as $root) {
            $rootReal = realpath($root);
            if ($rootReal !== false && self::inside($real, $rootReal)) {
                return $real;
            }
        }

        throw WorkException::invalid('The seed path is outside the folders allowed for development repositories.');
    }

    public static function inside(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }

        return $path === $root || str_starts_with($path, $root . '/');
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('#^[A-Za-z]:#', $path) === 1;
    }
}
