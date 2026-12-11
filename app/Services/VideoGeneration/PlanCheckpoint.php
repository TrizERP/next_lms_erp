<?php

namespace App\Services\VideoGeneration;

/**
 * What a plan run has already written (the outline and every authored chunk of scenes), kept on disk per project so a retry after a
 * provider failure continues from there instead of paying for the same model calls again. It holds scene text only, never a credential.
 * A checkpoint belongs to one signature (chapter, configuration and concepts); any other signature is ignored and overwritten.
 */
final class PlanCheckpoint
{
    public function __construct(private readonly string $path)
    {
    }

    public static function forProject(int $projectId): self
    {
        return new self(storage_path('app/video-plan-checkpoints/project-' . $projectId . '.json'));
    }

    /** @return array{outline:?array<string,mixed>,scenes:list<array<string,mixed>>,repaired:?array{round:int,scenes:list<array<string,mixed>>}} */
    public function load(string $signature): array
    {
        $empty = ['outline' => null, 'scenes' => [], 'repaired' => null];
        if (!is_file($this->path)) {
            return $empty;
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($data) || ($data['signature'] ?? null) !== $signature || !is_array($data['outline'] ?? null)) {
            return $empty;
        }

        $repaired = $data['repaired'] ?? null;

        return [
            'outline' => $data['outline'],
            'scenes' => array_values((array) ($data['scenes'] ?? [])),
            'repaired' => is_array($repaired) && is_array($repaired['scenes'] ?? null) ? ['round' => (int) ($repaired['round'] ?? 0), 'scenes' => array_values($repaired['scenes'])] : null,
        ];
    }

    /**
     * @param array<string,mixed> $outline
     * @param list<array<string,mixed>> $scenes the authored scenes
     * @param null|array{round:int,scenes:list<array<string,mixed>>} $repaired the scenes after a repair round, so a retry does not pay for it again
     */
    public function save(string $signature, array $outline, array $scenes, ?array $repaired = null): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->path, json_encode(['signature' => $signature, 'outline' => $outline, 'scenes' => $scenes, 'repaired' => $repaired], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
