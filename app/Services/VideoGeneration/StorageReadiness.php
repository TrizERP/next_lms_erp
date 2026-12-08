<?php

namespace App\Services\VideoGeneration;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Can the database hold a finished video? A render takes about an hour, so a missing `content_master.video_data` column has to be found
 * BEFORE it starts, not at the last step. Only new render requests use this: a render already running, and a storage-only retry once the
 * column exists, are never blocked by it.
 */
class StorageReadiness
{
    /** @return array{ok:bool,problems:list<string>} */
    public function check(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget('video-storage-readiness');
        }

        // A short cache: an administrator who applies the update should not have to wait to render. A "not ready" answer is cached for 15 s only.
        $cached = Cache::get('video-storage-readiness');
        if (is_array($cached)) {
            return $cached;
        }
        $result = $this->run();
        Cache::put('video-storage-readiness', $result, $result['ok'] ? 60 : 15);

        return $result;
    }

    public function ok(): bool
    {
        return $this->check()['ok'];
    }

    /** @return array{ok:bool,problems:list<string>} */
    private function run(): array
    {
        try {
            if (!Schema::hasTable('content_master')) {
                return ['ok' => false, 'problems' => ['The content library table (content_master) was not found.']];
            }
            if (!Schema::hasColumn('content_master', 'video_data')) {
                return ['ok' => false, 'problems' => ['The database is not set up to hold videos yet: content_master.video_data is missing. Ask an administrator to apply the video storage update before generating a video.']];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'problems' => ['The database could not be checked for video storage. Try again in a moment.']];
        }

        return ['ok' => true, 'problems' => []];
    }
}
