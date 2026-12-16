<?php

namespace App\Domain\AI\DevPilot\Work;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * TypeScript check of a sandbox's changed Next.js files against the real frontend application, run by the server (the sandbox itself
 * may not start programs). A mistake such as a prop that does not exist passes a PHP syntax check and the sandbox tests, then fails
 * `next build`; here it fails the tests instead, so the error-fixing agent sees it. The real files are never touched: the sandbox copy
 * is read through ts-check.cjs --overlay.
 *
 * @phpstan-type Result array{status: string, reason: string|null, problems: array<int, array{file: string, line: int, message: string}>}
 */
final class FrontendTypeCheck
{
    /**
     * @param  string  $sandboxRepo  the sandbox repository folder (it holds the changed files under frontend/)
     * @param  string  $frontendRoot  the real Next.js folder, '' when it is not on this machine
     * @return array{status: string, reason: string|null, problems: array<int, array{file: string, line: int, message: string}>}
     */
    public static function check(string $sandboxRepo, string $frontendRoot): array
    {
        $copy = rtrim(str_replace('\\', '/', $sandboxRepo), '/') . '/frontend';
        if (! is_dir($copy)) {
            return self::result('none', 'The sandbox holds no frontend files.');
        }
        $node = (new ExecutableFinder())->find('node');
        $checker = __DIR__ . '/ts-check.cjs';
        if ($frontendRoot === '' || ! is_dir($frontendRoot) || $node === null || ! is_file($checker)) {
            return self::result('skipped', $node === null ? 'node is not available on this server.' : 'The frontend folder is not on this server.');
        }

        $changed = self::changed($copy, rtrim(str_replace('\\', '/', $frontendRoot), '/'));
        if ($changed === []) {
            return self::result('none', 'No TypeScript file differs from the real application.');
        }

        $run = new Process([$node, $checker, '--overlay=' . $copy, ...$changed], $frontendRoot, null, null, 240);
        try {
            $run->run();
        } catch (\Throwable $e) {
            return self::result('skipped', 'The TypeScript check could not run: ' . $e->getMessage());
        }
        $out = json_decode(trim($run->getOutput()), true);
        if (! is_array($out) || ! isset($out['status'])) {
            return self::result('skipped', 'The TypeScript check gave no result.');
        }

        return ['status' => (string) $out['status'], 'reason' => $out['reason'] ?? null, 'problems' => array_values($out['problems'] ?? [])];
    }

    /** One line per problem, for test output. @param array<int, array{file: string, line: int, message: string}> $problems */
    public static function describe(array $problems): string
    {
        return implode("\n", array_map(static fn (array $p) => "FAIL frontend/{$p['file']} (TypeScript, line {$p['line']}): {$p['message']}", array_slice($problems, 0, 8)));
    }

    /** @return array<int, string> sandbox .ts/.tsx files (relative to the frontend folder) that differ from the real application */
    private static function changed(string $copy, string $real): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($copy, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = str_replace('\\', '/', $f->getPathname());
            if (! $f->isFile() || preg_match('/\.tsx?$/i', $p) !== 1 || str_contains($p, '/node_modules/')) {
                continue;
            }
            $rel = substr($p, strlen($copy) + 1);
            $live = $real . '/' . $rel;
            $same = is_file($live) && str_replace("\r\n", "\n", (string) file_get_contents($live)) === str_replace("\r\n", "\n", (string) file_get_contents($p));
            if (! $same) {
                $out[] = $rel;
            }
        }
        sort($out);

        return $out;
    }

    /** @return array{status: string, reason: string|null, problems: array<int, array{file: string, line: int, message: string}>} */
    private static function result(string $status, string $reason): array
    {
        return ['status' => $status, 'reason' => $reason, 'problems' => []];
    }
}
