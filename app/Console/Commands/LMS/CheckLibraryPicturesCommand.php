<?php

namespace App\Console\Commands\LMS;

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImagePictureCheck;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\ImageReviewService;
use App\Services\ImageLibrary\ImageStorage;
use App\Services\ImageLibrary\Review\PictureCheckService;
use App\Services\ImageLibrary\Review\PictureJudge;
use App\Services\ImageLibrary\Review\PictureJudgeException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Grade the pictures already waiting in the review queue against the topic each one was found for.
 *
 *   php artisan image-library:check-pictures --limit=20
 *   php artisan image-library:check-pictures --limit=50 --reject-failed
 *
 * WHAT IT WRITES. For each picture: one row in image_library_picture_checks, the grade on the picture itself (ai_model,
 * prompt_version, ai_confidence), an `ai_check` line in its history, and `accuracy_status = ai_checked` when it passed and nobody had
 * looked at it yet. That is all by default. With --reject-failed a picture graded 0-1 is also moved to `rejected` (as the harvester
 * would have refused it); the verdict stays on record, so a person can overrule it.
 *
 * NOTHING IS APPROVED. A pass means "worth a teacher's time". Each picture is one paid call on the AI key set for the module
 * "Image Library Picture Check", so --max-checks caps the spend; a picture already graded under the current prompt is skipped free.
 */
class CheckLibraryPicturesCommand extends Command
{
    protected $signature = 'image-library:check-pictures
        {--limit=50 : most pictures to look at}
        {--max-checks=50 : most paid picture-check calls this run may make}
        {--asset= : only this asset id}
        {--reject-failed : move pictures graded 0-1 to rejected (default: only record the grade)}';

    protected $description = 'Grade queued Image Library candidates against their topic with the AI picture check (never approves)';

    public function handle(PictureJudge $judge, ImageStorage $storage, ImageReviewService $review): int
    {
        if (!$judge->isAvailable()) {
            $this->error('No AI provider is configured for "Image Library Picture Check". Set a key for that module in AI & Intelligence → AI Providers.');

            return self::FAILURE;
        }

        $service = new PictureCheckService($judge);
        $maxChecks = max(1, (int) $this->option('max-checks'));
        $platform = (int) config('image_library.platform_tenant', 1);
        $this->info(sprintf('Picture check: %s, at most %d call(s).', $judge->describe(), $maxChecks));

        $assets = ImageAsset::query()
            ->where('sub_institute_id', $platform)
            ->where('status', ImageAsset::STATUS_CANDIDATE)
            ->where('accuracy_status', 'unreviewed')
            ->when($this->option('asset'), fn ($q) => $q->where('id', (int) $this->option('asset')))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $seen = ['checked' => 0, 'passed' => 0, 'failed' => 0, 'rejected' => 0, 'free' => 0, 'unreadable' => 0, 'no topic' => 0];
        $stopped = null;

        foreach ($assets as $asset) {
            $topicId = (int) $asset->alignments()->whereNotNull('topic_id')->orderBy('id')->value('topic_id');
            $brief = $topicId > 0 ? ImageTopicBrief::where('sub_institute_id', $platform)->where('topic_id', $topicId)->first() : null;
            if ($brief === null) {
                $seen['no topic']++;
                $this->line(sprintf('  #%d %s: not linked to a topic, skipped', $asset->id, mb_strimwidth((string) $asset->title, 0, 48, '...')));
                continue;
            }

            $verdict = $service->earlier((string) $asset->source_system, (string) $asset->source_asset_id, $topicId);
            if ($verdict !== null) {
                $seen['free']++;
            } else {
                if ($service->asked >= $maxChecks) {
                    $stopped = sprintf('the %d call(s) allowed by --max-checks are used. Run again to continue', $maxChecks);
                    break;
                }
                $file = $asset->files()->whereIn('kind', ['preview', 'hd', 'original'])->orderByRaw("FIELD(kind, 'preview', 'hd', 'original')")->first();
                if ($file === null) {
                    $seen['unreadable']++;
                    continue;
                }
                try {
                    $verdict = $service->check((string) $asset->source_system, (string) $asset->source_asset_id, $brief, $storage->get($file->path));
                    $seen['checked']++;
                } catch (PictureJudgeException $e) {
                    if ($e->outage) {
                        $stopped = 'the picture check stopped answering: ' . $e->getMessage();
                        break;
                    }
                    $seen['unreadable']++;
                    $this->line(sprintf('  #%d: unreadable reply (%s), left as it was', $asset->id, $e->getMessage()));
                    continue;
                } catch (\Throwable $e) {
                    $seen['unreadable']++;
                    $this->line(sprintf('  #%d: could not read the stored picture (%s)', $asset->id, mb_substr($e->getMessage(), 0, 80)));
                    continue;
                }
            }

            $service->annotate($asset, $verdict);
            $verdict->passes() ? $seen['passed']++ : $seen['failed']++;

            $outcome = ImagePictureCheck::OUTCOME_STORED;
            if (!$verdict->passes() && $this->option('reject-failed')) {
                DB::transaction(fn () => $review->reject($asset, null, sprintf('Picture check: grade %d (%s). A person can overrule this.', $verdict->grade, implode(', ', $verdict->reasons))));
                $outcome = ImagePictureCheck::OUTCOME_DROPPED;
                $seen['rejected']++;
            }
            $service->record($verdict, (string) $asset->source_system, (string) $asset->source_asset_id, $topicId, $outcome, (int) $asset->id);

            $this->line(sprintf(
                '  #%d grade %d %-9s %s%s | topic: %s',
                $asset->id, $verdict->grade, '[' . $verdict->kind . ']', mb_strimwidth((string) $asset->title, 0, 40, '...'),
                $verdict->passes() ? '' : ' (' . implode(', ', $verdict->reasons) . ')',
                mb_strimwidth((string) $brief->topic_name, 0, 36, '...'),
            ));
        }

        $this->newLine();
        $this->info(sprintf(
            '%d of %d picture(s) looked at: %d passed (worth a teacher), %d graded 0-1, %d already graded earlier (free), %d rejected, %d unreadable, %d with no topic.',
            $seen['passed'] + $seen['failed'], $assets->count(), $seen['passed'], $seen['failed'], $seen['free'], $seen['rejected'], $seen['unreadable'], $seen['no topic'],
        ));
        if ($stopped !== null) {
            $this->warn('Stopped early: ' . $stopped . '.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
