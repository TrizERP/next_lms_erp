<?php

namespace App\Services\ImageLibrary\Harvest;

use App\Models\ImageLibrary\ImageAlignment;
use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageTopicBrief;
use App\Models\ImageLibrary\ImagePictureCheck;
use App\Services\ImageLibrary\ImageIngestService;
use App\Services\ImageLibrary\ImageReviewService;
use App\Services\ImageLibrary\Review\PictureCheckService;
use Illuminate\Support\Facades\DB;

/**
 * Finds pictures on Wikimedia Commons for one topic's approved search phrases and puts them in the library.
 *
 * ONE TOPIC AT A TIME, DRIVEN BY ITS BRIEF. The query is what a teacher approved a good picture of this topic looks like
 * (image_library_topic_briefs.visual_terms), not a bulk copy of Commons. A handful of well-chosen pictures per topic is the aim:
 * every picture enters as a `candidate` and a teacher approves it, so quantity here is review work later.
 *
 * HOW A TOPIC IS FILLED
 *   1. If it already has enough pictures, it is skipped without a single request (so a run can be repeated or resumed).
 *   2. Each of its first few phrases is searched in full and then in shorter forms, because Commons needs every word to match.
 *   3. Every hit goes through CommonsFileMapper (format, size, licence, credit, language, relevance) and is scored.
 *   4. Hits are interleaved across phrases, so the three pictures cover different phrases rather than three of the same diagram.
 *   5. The same Commons file found for another topic is not downloaded again: it gains a link to this topic, which is what a
 *      picture that teaches two topics should have. (With the picture check on, it is linked only if the check has already passed
 *      it for THIS topic: a picture that was right for one topic is not assumed right for another.)
 *   6. With the picture check on (withPictureCheck), each downloaded picture is graded against the topic BEFORE it is stored, and one
 *      graded 0-1 is dropped, its verdict kept in image_library_picture_checks. The word-matching rule alone puts a usable picture
 *      in front of a teacher about one time in four (docs/image-library/eval/DECISION.md), so a run without the check is a decision
 *      to hand teachers three wrong pictures for every good one. A check that cannot answer ENDS the run: pictures are never stored
 *      unchecked on the quiet.
 *
 * Everything goes through ImageIngestService, so a harvested picture meets exactly the rules an uploaded one does.
 */
final class CommonsHarvester
{
    public function __construct(
        private readonly ImageIngestService $ingest,
        private readonly ImageReviewService $review,
        private readonly CommonsClient $client,
        private readonly CommonsFileMapper $mapper,
        private readonly array $options = [],
    ) {
    }

    /** Consecutive pictures that could not be stored (storage or database errors). */
    private int $errorsInARow = 0;

    private ?PictureCheckService $check = null;

    /** Most paid picture checks this run may make. */
    private int $checkBudget = 0;

    /**
     * Grade every downloaded picture against its topic before storing it.
     *
     * @param int $maxChecks  paid calls this harvester may make in total; the run ends when they are spent
     */
    public function withPictureCheck(PictureCheckService $check, int $maxChecks): static
    {
        $this->check = $check;
        $this->checkBudget = max(0, $maxChecks);

        return $this;
    }

    /** Paid picture-check calls made so far. */
    public function checksAsked(): int
    {
        return $this->check?->asked ?? 0;
    }

    public function blocked(): bool
    {
        return $this->client->blocked();
    }

    /** True when storing has failed three times running: stop, do not keep downloading. */
    public function broken(): bool
    {
        return $this->errorsInARow >= 3;
    }

    /**
     * @param array{user_id:?int,sub_institute_id:int} $actor
     * @return array{status:string,new:int,linked:int,failed:int,checked:int,dropped:int,wanted:int,have:int,skipped:array<string,int>,picked:array<int,string>}
     *         status: done | covered | no_terms | blocked (Wikimedia refusing) | broken (cannot store) | check_unavailable | check_budget
     */
    public function harvestTopic(ImageTopicBrief $brief, int $perTopic, int $termsPerTopic, bool $dryRun, array $actor): array
    {
        $have = $this->covered((int) $brief->topic_id);
        $out = ['status' => 'done', 'new' => 0, 'linked' => 0, 'failed' => 0, 'checked' => 0, 'dropped' => 0, 'wanted' => max(0, $perTopic - $have), 'have' => $have, 'skipped' => [], 'picked' => []];
        $topicId = (int) $brief->topic_id;

        if ($out['wanted'] === 0) {
            $out['status'] = 'covered';

            return $out;
        }

        $terms = array_slice(array_values(array_filter((array) $brief->visual_terms, 'strlen')), 0, max(1, $termsPerTopic));
        if ($terms === []) {
            $out['status'] = 'no_terms';

            return $out;
        }

        $lists = [];
        foreach ($terms as $term) {
            $lists[] = $this->gather($term, $out['skipped']);
            if ($this->client->blocked()) {
                $out['status'] = 'blocked';

                return $out;
            }
        }

        // Photographs of one series ("... - 02", "... - 03") count once per topic: three views of the same bridge is not three pictures.
        $usedSeries = [];

        foreach ($this->interleave($lists) as $candidate) {
            if ($out['new'] + $out['linked'] >= $out['wanted']) {
                break;
            }

            $series = $this->mapper->seriesKey((string) $candidate['title']);
            if ($series !== '' && isset($usedSeries[$series])) {
                $out['skipped']['same series'] = ($out['skipped']['same series'] ?? 0) + 1;
                continue;
            }

            $existing = ImageAsset::withTrashed()->where('sub_institute_id', $actor['sub_institute_id'])
                ->where('source_system', 'commons')->where('source_asset_id', $candidate['file_title'])->first();
            if ($existing) {
                // A picture a teacher rejected (or that was taken down or removed) stays out: a re-run must not bring it back
                // by linking it to another topic.
                if ($existing->trashed() || in_array($existing->status, [ImageAsset::STATUS_REJECTED, ImageAsset::STATUS_TAKEDOWN, ImageAsset::STATUS_ARCHIVED], true)) {
                    $out['skipped']['previously rejected'] = ($out['skipped']['previously rejected'] ?? 0) + 1;
                    continue;
                }
                // Stored for another topic. With the check on it joins this one only if it has already passed for THIS topic.
                if ($this->check !== null && !($this->check->earlier('commons', $candidate['file_title'], $topicId)?->passes() ?? false)) {
                    $out['skipped']['stored for another topic, not checked for this one'] = ($out['skipped']['stored for another topic, not checked for this one'] ?? 0) + 1;
                    continue;
                }
                if ($this->link($existing, $brief, $dryRun)) {
                    $out['linked']++;
                    $out['picked'][] = 'linked ' . $candidate['title'];
                }
                // Linked just now or before, this topic has this series: another shot of it adds nothing.
                $usedSeries[$series] = true;
                continue;
            }

            if ($dryRun) {
                $out['new']++;
                $out['picked'][] = sprintf('%s [%s, %s]', $candidate['title'], $candidate['license_code'], $candidate['image_type_hint'] ?? 'kind unknown');
                $usedSeries[$series] = true;
                continue;
            }

            // A picture the check already turned away for this topic is not even downloaded again.
            $earlier = $this->check?->earlier('commons', $candidate['file_title'], $topicId);
            if ($earlier !== null && !$earlier->passes()) {
                $reason = 'picture check (earlier): ' . PictureCheckService::mainReason($earlier);
                $out['skipped'][$reason] = ($out['skipped'][$reason] ?? 0) + 1;
                continue;
            }

            $download = $this->client->download($candidate['download_url']);
            if ($download === null) {
                $out['failed']++;
                if ($this->client->blocked()) {
                    $out['status'] = 'blocked';

                    return $out;
                }
                continue;
            }

            $verdict = null;
            if ($this->check !== null) {
                $gate = $this->check->gate('commons', $candidate['file_title'], $brief, $download['bytes'], $earlier, $this->checkBudget);

                if ($gate['action'] === PictureCheckService::BUDGET) {
                    $out['status'] = 'check_budget';

                    return $out;
                }
                if ($gate['action'] === PictureCheckService::OUTAGE) {
                    // It will fail the next picture too. Stop: storing pictures unchecked is the thing this step exists to prevent.
                    $out['status'] = 'check_unavailable';
                    $out['skipped']['picture check unavailable: ' . mb_substr((string) $gate['reason'], 0, 60)] = 1;

                    return $out;
                }
                if ($gate['action'] === PictureCheckService::UNREADABLE) {
                    // This one picture got no usable answer. It is left out and not recorded, so a later run asks again.
                    $out['skipped']['picture check: unreadable reply'] = ($out['skipped']['picture check: unreadable reply'] ?? 0) + 1;
                    continue;
                }

                $out['checked'] += $earlier === null ? 1 : 0;
                if ($gate['action'] === PictureCheckService::DROP) {
                    $out['dropped']++;
                    $reason = 'picture check: ' . $gate['reason'];
                    $out['skipped'][$reason] = ($out['skipped'][$reason] ?? 0) + 1;
                    continue;
                }
                $verdict = $gate['verdict'];
            }

            try {
                $result = $this->ingest->ingest($download['bytes'], $this->meta($candidate, $brief), $actor);
                $this->errorsInARow = 0;
            } catch (\Throwable $e) {
                // Storage or the database refused. One bad file is skipped; three in a row mean something is wrong that more
                // requests to Wikimedia will not fix, so the run stops rather than download hundreds of pictures it cannot keep.
                $out['failed']++;
                $key = 'error: ' . mb_substr($e->getMessage(), 0, 70);
                $out['skipped'][$key] = ($out['skipped'][$key] ?? 0) + 1;
                if (++$this->errorsInARow >= 3) {
                    $out['status'] = 'broken';

                    return $out;
                }
                continue;
            }

            switch ($result['outcome']) {
                case ImageIngestService::CREATED:
                    $out['new']++;
                    $out['picked'][] = $candidate['title'] . ($verdict !== null ? sprintf(' [check %d/3]', $verdict->grade) : '');
                    $usedSeries[$series] = true;
                    if ($verdict !== null && $result['asset']) {
                        $this->check->annotate($result['asset'], $verdict);
                        $this->check->settle('commons', $candidate['file_title'], $topicId, ImagePictureCheck::OUTCOME_STORED, (int) $result['asset']->id);
                    }
                    break;
                case ImageIngestService::DUPLICATE:
                    // The same bytes under another Commons name: share it rather than store it twice.
                    if ($result['asset'] && $this->link($result['asset'], $brief, false)) {
                        $out['linked']++;
                        $out['picked'][] = 'linked ' . $candidate['title'];
                        $usedSeries[$series] = true;
                        if ($verdict !== null) {
                            $this->check->settle('commons', $candidate['file_title'], $topicId, ImagePictureCheck::OUTCOME_STORED, (int) $result['asset']->id);
                        }
                    }
                    break;
                default:
                    $key = 'ingest: ' . mb_substr((string) $result['reason'], 0, 40);
                    $out['skipped'][$key] = ($out['skipped'][$key] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** How many live pictures already teach this topic. */
    private function covered(int $topicId): int
    {
        return (int) DB::table('image_library_alignments as al')
            ->join('image_library_assets as a', 'a.id', '=', 'al.asset_id')
            ->where('al.topic_id', $topicId)
            ->whereNull('a.deleted_at')
            ->whereNotIn('a.status', [ImageAsset::STATUS_REJECTED, ImageAsset::STATUS_TAKEDOWN, ImageAsset::STATUS_ARCHIVED])
            ->distinct()->count('a.id');
    }

    /**
     * Usable files for one phrase, best first. Tries the phrase in full, then shorter forms, until there are enough to choose from.
     *
     * @param array<string,int> $skipped reasons files were turned away, added to
     * @return array<int,array<string,mixed>>
     */
    private function gather(string $term, array &$skipped): array
    {
        $found = [];
        foreach ($this->mapper->queryForms($term) as $form) {
            $pages = $this->client->search($form, (int) ($this->options['results_per_query'] ?? 30), (int) ($this->options['max_width'] ?? 1920));
            if ($pages === null) {
                if ($this->client->blocked()) {
                    break;
                }
                continue;
            }

            foreach ($pages as $page) {
                $mapped = $this->mapper->map((array) $page, $term);
                if (!$mapped['ok']) {
                    $skipped[$mapped['reason']] = ($skipped[$mapped['reason']] ?? 0) + 1;
                    continue;
                }
                $found[$mapped['candidate']['file_title']] ??= $mapped['candidate'];
            }

            if (count($found) >= 6) {
                break;
            }
        }

        usort($found, fn ($a, $b) => $this->mapper->score($b) <=> $this->mapper->score($a));

        return array_values($found);
    }

    /**
     * Best of each phrase in turn, so the picks differ. A file offered by two phrases appears once.
     *
     * @param array<int,array<int,array<string,mixed>>> $lists
     * @return array<int,array<string,mixed>>
     */
    private function interleave(array $lists): array
    {
        $out = [];
        $seen = [];
        for ($i = 0, $longest = max([0, ...array_map('count', $lists)]); $i < $longest; $i++) {
            foreach ($lists as $list) {
                $candidate = $list[$i] ?? null;
                if ($candidate !== null && !isset($seen[$candidate['file_title']])) {
                    $seen[$candidate['file_title']] = true;
                    $out[] = $candidate;
                }
            }
        }

        return $out;
    }

    /** @return array<string,mixed> the ingest metadata for a candidate */
    private function meta(array $c, ImageTopicBrief $brief): array
    {
        return [
            'title' => $c['title'],
            'alt_text' => $c['alt_text'],
            'long_description' => $c['description'] !== '' ? $c['description'] : null,
            'keywords_en' => $c['keywords'],
            'image_type' => $c['image_type_hint'],
            'has_text' => $c['label_lang'] !== null,
            'label_langs' => $c['label_lang'] !== null ? [$c['label_lang']] : [],
            'license_code' => $c['license_code'],
            'license_url' => $c['license_url'],
            'creator' => $c['creator'],
            'source_system' => 'commons',
            'source_asset_id' => $c['file_title'],
            'source_url' => $c['source_url'],
            'visibility' => ImageAsset::VISIBILITY_PLATFORM,
            'alignment_source' => 'ai',
            'alignments' => [$this->alignmentFor($brief)],
        ];
    }

    /** @return array<string,mixed> */
    private function alignmentFor(ImageTopicBrief $brief): array
    {
        return [
            'board' => (config('lms_content_boards.tenant_boards', [])[(int) $brief->sub_institute_id] ?? null),
            'standard_id' => $brief->standard_id,
            'subject_id' => $brief->subject_id,
            'chapter_id' => $brief->chapter_id,
            'topic_id' => $brief->topic_id,
            'relevance' => 'primary',
        ];
    }

    /** Link an existing picture to this topic. True when a link was added (or, in a dry run, would be). */
    private function link(ImageAsset $asset, ImageTopicBrief $brief, bool $dryRun): bool
    {
        $exists = ImageAlignment::query()->where('asset_id', $asset->id)->where('topic_id', $brief->topic_id)->exists();
        if ($exists) {
            return false;
        }
        if ($dryRun) {
            return true;
        }

        ImageAlignment::create($this->alignmentFor($brief) + ['asset_id' => $asset->id, 'source' => 'ai']);
        $this->review->refreshSearchText($asset);

        return true;
    }
}
