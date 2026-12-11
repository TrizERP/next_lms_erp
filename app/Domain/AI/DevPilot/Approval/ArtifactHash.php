<?php

namespace App\Domain\AI\DevPilot\Approval;

/** What an approval is bound to. The same functions are used to ask for approval and to check it, so they cannot drift. */
final class ArtifactHash
{
    /** @param array<string, string> $files path => content (the sensitive subset) */
    public static function fileChange(array $files): string
    {
        ksort($files);
        $parts = [];
        foreach ($files as $path => $content) {
            $parts[] = $path . ':' . hash('sha256', $content);
        }

        return hash('sha256', 'file_change|' . implode('|', $parts));
    }

    public static function commit(string $stagedDiff, string $message, string $branch): string
    {
        return hash('sha256', 'commit|' . $branch . '|' . $message . '|' . hash('sha256', $stagedDiff));
    }

    public static function pullRequest(string $head, string $base, string $title, string $body, string $commit): string
    {
        return hash('sha256', 'pull_request|' . implode('|', [$head, $base, $title, hash('sha256', $body), $commit]));
    }
}
