<?php

namespace App\Domain\AI\DevPilot\Audit;

use App\Domain\AI\DevPilot\Sandbox\SecretScrubber;
use Closure;

/**
 * The pilot's own append-only record of what was asked, refused, approved and done. It lives in the workspace's control
 * directory (outside anything an agent can write) so it survives whatever happens to the database, and it can be mirrored
 * into the platform's `ai_audit_logs` through `$mirror`.
 */
final class DevAuditTrail
{
    /** @param (Closure(string, array<string, mixed>): void)|null $mirror */
    public function __construct(
        private readonly string $controlPath,
        private readonly string $runKey,
        private readonly int $instituteId,
        private readonly ?Closure $mirror = null,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function record(string $event, array $payload = []): void
    {
        $payload = SecretScrubber::scrubArray($payload);
        $line = json_encode([
            'at' => gmdate('c'),
            'event' => $event,
            'run_key' => $this->runKey,
            'institute_id' => $this->instituteId,
            'payload' => $payload,
        ], JSON_UNESCAPED_SLASHES) . "\n";

        if (is_dir($this->controlPath)) {
            @file_put_contents($this->controlPath . DIRECTORY_SEPARATOR . 'audit.jsonl', $line, FILE_APPEND | LOCK_EX);
        }

        if ($this->mirror !== null) {
            try {
                ($this->mirror)($event, $payload);
            } catch (\Throwable) {
                // An audit mirror failure must never change what the pilot did.
            }
        }
    }

    /** @return array<int, array<string, mixed>> */
    public static function read(string $controlPath, int $limit = 200): array
    {
        $file = $controlPath . DIRECTORY_SEPARATOR . 'audit.jsonl';
        if (! is_file($file)) {
            return [];
        }
        $rows = [];
        foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -$limit) as $line) {
            $row = json_decode($line, true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
