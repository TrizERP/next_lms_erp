<?php

namespace App\Console\Commands\LMS;

use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\Harvest\CommonsClient;
use App\Services\ImageLibrary\Harvest\CommonsFileMapper;
use App\Services\ImageLibrary\Harvest\CommonsHarvester;
use App\Services\ImageLibrary\ImageIngestService;
use App\Services\ImageLibrary\ImageReviewService;
use App\Services\ImageLibrary\LicenseGate;
use App\Services\ImageLibrary\Review\PictureCheckService;
use App\Services\ImageLibrary\Review\PictureJudge;
use Illuminate\Console\Command;

/**
 * Fill the Image Library from Wikimedia Commons, one topic at a time, from the topic keyword list.
 *
 *   php artisan image-library:harvest-commons --standard=43 --dry-run --limit-topics=5
 *   php artisan image-library:harvest-commons --standard=43 --subject=3975 --per-topic=3
 *
 * WHAT IT WRITES. Real pictures to the library's storage (Spaces) and rows to the image_library_* tables, as platform pictures in
 * status `candidate`: nothing is listed to schools until a teacher approves it. Run with --dry-run first: it searches and shows
 * what it would take, and writes nothing.
 *
 * SAFE TO REPEAT AND TO STOP. A topic that already has enough pictures is skipped with no request, so a run can be interrupted
 * and started again, or topped up with a bigger --per-topic. It stops by itself if Wikimedia starts refusing requests.
 *
 * THE PICTURE CHECK. Every downloaded picture is graded against its topic by a vision model BEFORE it is stored, and one graded 0-1
 * is dropped (its verdict is kept in image_library_picture_checks). The evaluation (docs/image-library/eval/DECISION.md) found the
 * word-matching rule alone puts a usable picture in front of a teacher about one time in four, so the check is required: the run
 * refuses to start without a configured provider unless --no-check is given, and it ENDS if the check stops answering. Each check is
 * one paid call on the AI key set for the module "Image Library Picture Check", so --max-checks caps a run's spend. Dry runs make
 * no calls. The check never approves anything.
 */
class HarvestCommonsImagesCommand extends Command
{
    protected $signature = 'image-library:harvest-commons
        {--standard= : standard.id whose topics are harvested (e.g. 43 for Std 10)}
        {--subject= : only this subject.id}
        {--topic= : only this topic.id}
        {--priority=1,2 : topic priorities to harvest (1 core, 2 useful, 3 none needed)}
        {--per-topic= : pictures wanted per topic (default from config)}
        {--terms= : search phrases tried per topic (default from config)}
        {--limit-topics= : stop after this many topics}
        {--max-minutes= : stop politely after this long}
        {--min-long-edge= : smallest long edge in px for a bitmap}
        {--max-checks=100 : most picture-check (paid AI) calls this run may make}
        {--no-check : store pictures WITHOUT the AI picture check (about 3 in 4 will be unusable)}
        {--dry-run : search and show what would be taken; write nothing}';

    protected $description = 'Harvest licensed teaching pictures from Wikimedia Commons into the Image Library, driven by the topic keyword list';

    public function handle(): int
    {
        $standard = (int) $this->option('standard');
        if ($standard <= 0) {
            $this->error('--standard is required: the standard.id whose topics are harvested.');

            return self::FAILURE;
        }

        $cfg = (array) config('image_library.harvest.commons');
        if ($this->option('min-long-edge')) {
            $cfg['min_long_edge'] = (int) $this->option('min-long-edge');
        }
        $perTopic = (int) ($this->option('per-topic') ?: $cfg['per_topic']);
        $terms = (int) ($this->option('terms') ?: $cfg['terms_per_topic']);
        $dryRun = (bool) $this->option('dry-run');
        $priorities = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('priority')))));
        $deadline = $this->option('max-minutes') ? microtime(true) + 60 * (float) $this->option('max-minutes') : null;

        $gate = new LicenseGate((bool) config('image_library.include_publisher_textbook', true));
        $harvester = new CommonsHarvester(
            app(ImageIngestService::class),
            app(ImageReviewService::class),
            new CommonsClient($cfg),
            new CommonsFileMapper($gate, $cfg),
            $cfg,
        );

        // The picture check is the default and a dry run never spends on it. Starting a real run without a provider would store
        // pictures that are mostly wrong, so that is refused rather than quietly allowed.
        $checking = !$dryRun && !$this->option('no-check');
        if ($checking) {
            $judge = app(PictureJudge::class);
            if (!$judge->isAvailable()) {
                $this->error('No AI provider is configured for "Image Library Picture Check", so pictures cannot be checked before they are stored.');
                $this->line('Set a key for that module in AI & Intelligence → AI Providers (use its own paid key, not the shared pool), or pass --no-check to store unchecked pictures.');

                return self::FAILURE;
            }
            $maxChecks = max(1, (int) $this->option('max-checks'));
            $harvester->withPictureCheck(new PictureCheckService($judge), $maxChecks);
            $this->info(sprintf('Picture check on: %s, at most %d call(s) this run.', $judge->describe(), $maxChecks));
        } elseif (!$dryRun) {
            $this->warn('--no-check: pictures are stored WITHOUT being graded against their topic. In the evaluation about 3 in 4 such pictures were unusable.');
        }

        $query = ImageTopicBrief::query()
            ->where('sub_institute_id', (int) config('image_library.platform_tenant', 1))
            ->where('standard_id', $standard)
            ->whereIn('priority', $priorities)
            ->orderBy('priority')->orderBy('subject_id')->orderBy('chapter_id')->orderBy('topic_id');
        if ($this->option('subject')) {
            $query->where('subject_id', (int) $this->option('subject'));
        }
        if ($this->option('topic')) {
            $query->where('topic_id', (int) $this->option('topic'));
        }
        if ($this->option('limit-topics')) {
            $query->limit((int) $this->option('limit-topics'));
        }

        $briefs = $query->get();
        $this->info(sprintf('%s%d topics, up to %d picture(s) each, from %d phrase(s).', $dryRun ? '[dry run] ' : '', $briefs->count(), $perTopic, $terms));

        $actor = ['user_id' => null, 'sub_institute_id' => (int) config('image_library.platform_tenant', 1)];
        $totals = ['new' => 0, 'linked' => 0, 'failed' => 0, 'covered' => 0, 'empty' => 0, 'checked' => 0, 'dropped' => 0];
        $skipped = [];
        $stopped = null;

        foreach ($briefs as $i => $brief) {
            if ($deadline !== null && microtime(true) > $deadline) {
                $stopped = 'time limit reached';
                break;
            }

            $r = $harvester->harvestTopic($brief, $perTopic, $terms, $dryRun, $actor);
            $totals['new'] += $r['new'];
            $totals['linked'] += $r['linked'];
            $totals['failed'] += $r['failed'];
            $totals['checked'] += $r['checked'];
            $totals['dropped'] += $r['dropped'];
            $totals['covered'] += $r['status'] === 'covered' ? 1 : 0;
            $totals['empty'] += ($r['status'] === 'done' && $r['new'] + $r['linked'] === 0) ? 1 : 0;
            foreach ($r['skipped'] as $reason => $n) {
                $skipped[$reason] = ($skipped[$reason] ?? 0) + $n;
            }

            $this->line(sprintf(
                '[%d/%d] %s #%d %s: %s',
                $i + 1, $briefs->count(), 's' . $brief->subject_id, $brief->topic_id, mb_strimwidth((string) $brief->topic_name, 0, 48, '...'),
                $r['status'] === 'covered' ? 'already has ' . $r['have'] : sprintf(
                    '+%d new, %d linked%s%s',
                    $r['new'], $r['linked'],
                    $r['checked'] ? sprintf(' (%d checked, %d dropped)', $r['checked'], $r['dropped']) : '',
                    $r['failed'] ? ", {$r['failed']} download failed" : '',
                ),
            ));
            foreach ($r['picked'] as $line) {
                $this->line('        - ' . $line);
            }

            if ($r['status'] === 'blocked' || $harvester->blocked()) {
                $stopped = 'Wikimedia is refusing requests (429/403). Stopped to avoid being blocked: wait a while and run again';
                break;
            }
            if ($r['status'] === 'check_unavailable') {
                $stopped = 'the picture check stopped answering (provider down, or its quota is spent). Nothing was stored unchecked. Fix the key for "Image Library Picture Check" and run again: finished topics cost nothing';
                break;
            }
            if ($r['status'] === 'check_budget') {
                $stopped = sprintf('the %d picture-check call(s) allowed by --max-checks are used. Run again to continue (checked pictures are not paid for twice)', $harvester->checksAsked());
                break;
            }
            if ($r['status'] === 'broken' || $harvester->broken()) {
                $stopped = 'three pictures in a row could not be stored (storage or database). Nothing more was downloaded: check the errors above';
                break;
            }
        }

        $this->newLine();
        $this->info(sprintf(
            '%s%d new, %d linked to another topic, %d download(s) failed. %d topic(s) already covered, %d found nothing usable.',
            $dryRun ? '[dry run] would take: ' : '', $totals['new'], $totals['linked'], $totals['failed'], $totals['covered'], $totals['empty'],
        ));
        if ($checking) {
            $this->info(sprintf('Picture check: %d graded, %d kept, %d dropped (their verdicts are in image_library_picture_checks).', $totals['checked'], $totals['checked'] - $totals['dropped'], $totals['dropped']));
        }
        if ($skipped !== []) {
            arsort($skipped);
            $this->line('Files turned away: ' . implode(', ', array_map(fn ($r, $n) => "{$r} {$n}", array_keys($skipped), $skipped)));
        }
        if ($stopped !== null) {
            $this->warn('Stopped early: ' . $stopped . '.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
