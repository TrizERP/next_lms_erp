<?php

namespace App\Services\VideoGeneration;

use App\Models\lms\VideoProject;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Keeps the finished MP4 in the project's own work folder until it is safely in the content library.
 *
 * The renderer writes to the system temp folder, which the job cleans up. A failed database save used to lose that file, and the
 * only way back was to encode again. Here the file is copied next to the project's other files with a SHA-256 sidecar, so a
 * later attempt can verify it and run the save step alone: no voice, no frames, no ffmpeg.
 */
class DurableVideo
{
    public function __construct(private readonly VideoRenderer $renderer)
    {
    }

    public function relativePath(VideoProject $p): string
    {
        return $this->renderer->workDir($p) . '/video.mp4';
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk((string) config('video_generation.work_disk'));
    }

    public function absolutePath(VideoProject $p): string
    {
        return rtrim(str_replace('\\', '/', $this->disk()->path($this->relativePath($p))), '/');
    }

    /** Copies the temp MP4 into the project folder, verifies the copy byte for byte (size + SHA-256), writes the sidecar. Returns the relative path. */
    public function preserve(VideoProject $p, string $tempFile): string
    {
        if (!is_file($tempFile) || ($bytes = filesize($tempFile)) === false || $bytes <= 0) {
            throw new RuntimeException('The rendered video file is missing or empty.');
        }
        $final = $this->absolutePath($p);
        $dir = dirname($final);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not prepare the project folder to keep the video.');
        }
        $part = $final . '.part';
        if (!copy($tempFile, $part)) {
            @unlink($part);
            throw new RuntimeException('Could not copy the rendered video into the project folder.');
        }
        $sourceHash = hash_file('sha256', $tempFile);
        $copyHash = hash_file('sha256', $part);
        if ($sourceHash === false || $sourceHash !== $copyHash || filesize($part) !== $bytes) {
            @unlink($part);
            throw new RuntimeException('The kept copy of the video did not match the rendered file.');
        }
        if (!rename($part, $final)) {
            @unlink($part);
            throw new RuntimeException('Could not finish keeping the rendered video.');
        }
        file_put_contents($final . '.sha256.json', json_encode(['sha256' => $sourceHash, 'bytes' => $bytes, 'kept_at' => gmdate('c')]));

        return $this->relativePath($p);
    }

    /** The absolute path of the kept video when it exists and still matches its sidecar; otherwise null (the caller falls back to rendering). */
    public function verified(VideoProject $p): ?string
    {
        $file = $this->absolutePath($p);
        $sidecar = $file . '.sha256.json';
        if (!is_file($file) || !is_file($sidecar)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($sidecar), true);
        if (!is_array($meta) || !isset($meta['sha256'], $meta['bytes']) || filesize($file) !== (int) $meta['bytes']) {
            return null;
        }

        return hash_file('sha256', $file) === $meta['sha256'] ? $file : null;
    }

    /** Removes the kept MP4 and its sidecar; called only after the library row is read back, or when the video is discarded. */
    public function discard(VideoProject $p): void
    {
        $file = $this->absolutePath($p);
        foreach ([$file, $file . '.sha256.json', $file . '.part'] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }
}
