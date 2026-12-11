<?php

namespace App\Services\VideoGeneration;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Stores rendered video bytes in the project's content_master row.
 *
 * The row stays hidden until the teacher publishes it. Subtitles remain on the configured publish disk.
 */
class VideoStore
{
    public function __construct(private readonly SourceLoader $loader)
    {
    }

    /** Stores or updates the rendered video in content_master for the project's exact subject and chapter. */
    public function store(VideoProject $project, string $videoFile): int
    {
        if (!is_file($videoFile) || !is_readable($videoFile)) {
            throw new RuntimeException('The rendered video file is missing.');
        }
        $fileSize = filesize($videoFile);
        if ($fileSize === false || $fileSize <= 0) {
            throw new RuntimeException('The rendered video file is empty or unreadable.');
        }
        try {
            $this->ensureDatabaseCanStore($fileSize);
        } catch (Throwable $e) {
            Log::error('Video store pre-check failed', ['project_id' => $project->id, 'error' => $e->getMessage()]);
            throw new StoreException(StoreException::messageFor($e), previous: $e);
        }

        // PDO sends the bound video as one string: a 272 MB video needed more than the 512 MB default (the first ch 5 save died with
        // "Allowed memory size exhausted" and no row). Raise the limit for this process before anything is written; refuse clearly if we cannot.
        self::ensureMemoryFor($fileSize);

        $chapter = $this->loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
        if ($chapter === null) {
            throw new RuntimeException('Chapter not found for this school.');
        }

        $work = Storage::disk((string) config('video_generation.work_disk'));
        $disk = Storage::disk((string) config('video_generation.publish_disk'));
        $fileName = 'chapter_video_' . (int) $project->chapter_id . '_v' . (int) $project->version_number . '_' . time() . '.mp4';
        $subtitleUrl = null;
        $storedSubtitle = null;
        if ($project->vtt_path && $work->exists($project->vtt_path)) {
            $subtitlePath = 'public/lms_content_file/' . preg_replace('/\.mp4$/', '.vtt', $fileName);
            if (!$disk->put($subtitlePath, $work->get($project->vtt_path), 'public')) {
                throw new RuntimeException('Could not store the video subtitles.');
            }
            $storedSubtitle = $subtitlePath;
            $subtitleUrl = $disk->url($subtitlePath);
        }

        // The MP4 itself goes to the same public folder as every other library video, and the row's url points at its CDN address, never at
        // this server's own /media route (which was http://127.0.0.1:8000/... on a local install and unreachable for everyone else).
        try {
            $publishedVideo = $this->publishVideo($videoFile, $fileName, $fileSize);
        } catch (Throwable $e) {
            if ($storedSubtitle !== null) {
                $disk->delete($storedSubtitle);
            }
            Log::error('Video upload to the publish disk failed', ['project_id' => $project->id, 'error' => $e->getMessage()]);

            throw new StoreException('The video could not be uploaded to the content storage. The finished video is kept; Retry uploads it again without rendering.', previous: $e);
        }
        $videoUrl = $this->publicUrl($publishedVideo);
        // A re-saved video gets a new file name: the previous upload of this row is removed once the new one is in place.
        $previousFile = $project->content_master_id ? DB::table('content_master')->where('id', (int) $project->content_master_id)
            ->where('sub_institute_id', $project->sub_institute_id)->where('source', 'AI Video')->value('filename') : null;

        $videoStream = fopen($videoFile, 'rb');
        if ($videoStream === false) {
            if ($storedSubtitle !== null) {
                $disk->delete($storedSubtitle);
            }
            $disk->delete($publishedVideo);
            throw new RuntimeException('The rendered video could not be opened.');
        }

        try {
            $id = DB::transaction(function () use ($project, $chapter, $fileName, $fileSize, $subtitleUrl, $videoStream, $videoUrl): int {
                $payload = [
                    'grade_id' => (int) DB::table('standard')->where('id', $chapter['standard_id'])->value('grade_id'),
                    'standard_id' => $chapter['standard_id'],
                    'subject_id' => $chapter['subject_id'],
                    'chapter_id' => $chapter['id'],
                    'topic_id' => null,
                    'title' => mb_substr((string) $project->title, 0, 250),
                    'description' => $subtitleUrl ? 'Subtitles: ' . $subtitleUrl : null,
                    'file_folder' => '/lms_content_file',
                    'filename' => $fileName,
                    'file_type' => 'mp4',
                    'file_size' => $fileSize,
                    'video_data' => $videoStream,
                    'content_category' => (string) config('video_generation.content_category', 'Video'),
                    'source' => 'AI Video',
                    'sub_institute_id' => $project->sub_institute_id,
                    'basic_advance' => '1',
                ];

                $existingId = $project->content_master_id ? (int) $project->content_master_id : null;
                $existing = $existingId && DB::table('content_master')
                    ->where('id', $existingId)
                    ->where('sub_institute_id', $project->sub_institute_id)
                    ->where('source', 'AI Video')
                    ->exists();

                if ($existing) {
                    DB::table('content_master')
                        ->where('id', $existingId)
                        ->where('sub_institute_id', $project->sub_institute_id)
                        ->update($payload);
                    $id = $existingId;
                } else {
                    $id = (int) DB::table('content_master')->insertGetId($payload + [
                        'show_hide' => 0,
                        'created_by' => $project->created_by,
                    ]);
                }

                DB::table('content_master')->where('id', $id)->update(['url' => $videoUrl]);
                $project->forceFill(['content_master_id' => $id, 'video_path' => null])->save();

                return $id;
            });
            if (is_string($previousFile) && $previousFile !== '' && $previousFile !== $fileName && str_starts_with($previousFile, 'chapter_video_')) {
                $disk->delete('public/lms_content_file/' . $previousFile);
            }

            return $id;
        } catch (Throwable $e) {
            if ($storedSubtitle !== null) {
                $disk->delete($storedSubtitle);
            }
            $disk->delete($publishedVideo);
            Log::error('Video store failed', ['project_id' => $project->id, 'error' => $e->getMessage()]);

            // The message comes from the real database error (missing column, packet limit, dropped connection...), never a guess about size.
            throw new StoreException(StoreException::messageFor($e), previous: $e);
        } finally {
            fclose($videoStream);
        }
    }

    /**
     * Uploads the MP4 to the publish disk at public/lms_content_file/<fileName> (public, video/mp4) and checks the stored size.
     * Returns the disk path. Throws when the upload fails or is incomplete (a partial object is removed).
     */
    public function publishVideo(string $videoFile, string $fileName, int $fileSize): string
    {
        $disk = Storage::disk((string) config('video_generation.publish_disk'));
        $path = 'public/lms_content_file/' . $fileName;
        $in = fopen($videoFile, 'rb');
        if ($in === false) {
            throw new RuntimeException('The rendered video could not be opened for upload.');
        }
        try {
            $ok = $disk->writeStream($path, $in, ['visibility' => 'public', 'ContentType' => 'video/mp4', 'CacheControl' => 'public, max-age=31536000']);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
        if ($ok === false || (int) $disk->size($path) !== $fileSize) {
            $disk->delete($path);

            throw new RuntimeException('The uploaded video is incomplete on the publish disk.');
        }

        return $path;
    }

    /** Public address of a publish-disk path: the CDN base (video_generation.publish_url) when set, else the disk's own URL. */
    public function publicUrl(string $path): string
    {
        $base = rtrim((string) config('video_generation.publish_url', ''), '/');
        if ($base === '') {
            return Storage::disk((string) config('video_generation.publish_disk'))->url($path);
        }

        return $base . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
    }

    /** Bytes in a php.ini size ("512M", "2G", "-1" = unlimited -> PHP_INT_MAX). */
    public static function iniBytes(string $value): int
    {
        $v = trim($value);
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $v;
        $unit = strtoupper(substr($v, -1));

        return match ($unit) {
            'G' => $n * 1073741824,
            'M' => $n * 1048576,
            'K' => $n * 1024,
            default => $n,
        };
    }

    /** Memory one save needs: the video up to three times (stream read, bound string, driver buffer) plus room for the framework. */
    public static function memoryNeededFor(int $videoBytes): int
    {
        return 3 * $videoBytes + 268435456;
    }

    /** Raises memory_limit for this process when it is too low for this video; a StoreException (Retry-able) when PHP refuses. */
    public static function ensureMemoryFor(int $videoBytes): void
    {
        $need = self::memoryNeededFor($videoBytes);
        if (self::iniBytes((string) ini_get('memory_limit')) >= $need) {
            return;
        }
        $mb = (int) ceil($need / 1048576);
        if (ini_set('memory_limit', $mb . 'M') === false || self::iniBytes((string) ini_get('memory_limit')) < $need) {
            Log::error('Video store: memory_limit too low and cannot be raised', ['need_mb' => $mb, 'limit' => ini_get('memory_limit')]);

            throw new StoreException('The server does not allow enough memory to save a video of this size (about ' . $mb . ' MB needed). Ask an administrator to raise PHP memory_limit for the queue worker. The finished video is kept; Retry saves it without rendering.');
        }
    }

    public function hasStoredVideo(VideoProject $project): bool
    {
        return $project->content_master_id !== null
            && DB::table('content_master')->where('id', $project->content_master_id)
                ->where('sub_institute_id', $project->sub_institute_id)->whereNotNull('video_data')->exists();
    }

    /** Shows or hides the stored row; only the row of THIS school's project is touched. */
    public function setVisible(VideoProject $project, bool $visible): void
    {
        if (!$project->content_master_id) {
            throw new RuntimeException('This video is not in the content library yet.');
        }
        DB::table('content_master')->where('id', $project->content_master_id)
            ->where('sub_institute_id', $project->sub_institute_id)->where('source', 'AI Video')
            ->update(['show_hide' => $visible ? 1 : 0]);
    }

    /** Removes the unpublished library row when its project is discarded. */
    public function removeUnpublished(VideoProject $project): void
    {
        if (!$project->content_master_id) {
            return;
        }
        $row = DB::table('content_master')->where('id', $project->content_master_id)
            ->where('sub_institute_id', $project->sub_institute_id)->where('source', 'AI Video')->where('show_hide', 0);
        $file = (clone $row)->value('filename');
        if ($row->delete() > 0 && is_string($file) && str_starts_with($file, 'chapter_video_')) {
            // its uploaded MP4 goes with it (published copies are only ever this row's own file)
            Storage::disk((string) config('video_generation.publish_disk'))->delete('public/lms_content_file/' . $file);
        }
    }

    private function ensureDatabaseCanStore(int $fileSize): void
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $maxAllowedPacket = (int) (DB::selectOne('SELECT @@max_allowed_packet AS max_allowed_packet')->max_allowed_packet ?? 0);
        if ($maxAllowedPacket > 0 && $fileSize + 1048576 > $maxAllowedPacket) {
            throw new RuntimeException(sprintf(
                'This video is %s bytes, but MySQL max_allowed_packet is %s bytes. Increase max_allowed_packet above the video size before saving.',
                $fileSize,
                $maxAllowedPacket,
            ));
        }
    }
}
