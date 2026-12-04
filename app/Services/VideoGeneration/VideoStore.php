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
        $this->ensureDatabaseCanStore($fileSize);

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

        $videoStream = fopen($videoFile, 'rb');
        if ($videoStream === false) {
            if ($storedSubtitle !== null) {
                $disk->delete($storedSubtitle);
            }
            throw new RuntimeException('The rendered video could not be opened.');
        }

        try {
            return DB::transaction(function () use ($project, $chapter, $fileName, $fileSize, $subtitleUrl, $videoStream): int {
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

                DB::table('content_master')->where('id', $id)->update([
                    'url' => route('content-master.media', ['id' => $id]),
                ]);
                $project->forceFill(['content_master_id' => $id, 'video_path' => null])->save();

                return $id;
            });
        } catch (Throwable $e) {
            if ($storedSubtitle !== null) {
                $disk->delete($storedSubtitle);
            }
            Log::error('Video store failed', ['project_id' => $project->id, 'error' => $e->getMessage()]);

            throw new RuntimeException('The video was made but could not be saved to the content library. Check the database video-size limit and try again.', previous: $e);
        } finally {
            fclose($videoStream);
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
        DB::table('content_master')->where('id', $project->content_master_id)
            ->where('sub_institute_id', $project->sub_institute_id)->where('source', 'AI Video')
            ->where('show_hide', 0)->delete();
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
