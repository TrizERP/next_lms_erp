<?php

namespace App\Services\VideoGeneration;

use RuntimeException;

/**
 * Host-level locks for video rendering, built on flock so the operating system frees them when a process dies (a killed or restarted worker never
 * leaves a stuck lock). `project` stops two renders writing one frame folder; `slot` limits how many renders run on this host at once.
 */
class RenderLocks
{
    /** @return RenderLock */
    public function project(string $framesDir): RenderLock
    {
        $lock = $this->tryLock(rtrim($framesDir, '/\\') . '/.render.lock');
        if ($lock === null) {
            throw new RuntimeException('This video is already being rendered. Wait for it to finish before pressing Retry.');
        }

        return $lock;
    }

    /** @return RenderLock waits up to $waitSeconds for one of $max slots */
    public function slot(int $max, int $waitSeconds): RenderLock
    {
        $max = max(1, $max);
        $dir = storage_path('app/video-generation/.slots');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not prepare the render queue on this server.');
        }
        $deadline = time() + max(0, $waitSeconds);
        do {
            for ($i = 0; $i < $max; $i++) {
                $lock = $this->tryLock("{$dir}/slot-{$i}.lock");
                if ($lock !== null) {
                    return $lock;
                }
            }
            if (time() >= $deadline) {
                break;
            }
            sleep(min(5, max(1, $deadline - time())));
        } while (true);

        throw new RuntimeException('Other videos are rendering on the server right now. Press Retry in a few minutes; saved frames are kept.');
    }

    private function tryLock(string $path): ?RenderLock
    {
        $h = @fopen($path, 'c');
        if ($h === false) {
            throw new RuntimeException('Could not open a render lock on this server.');
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);

            return null;
        }

        return new RenderLock($h);
    }
}
