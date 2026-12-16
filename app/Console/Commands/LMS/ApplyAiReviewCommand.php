<?php

namespace App\Console\Commands\LMS;

use App\Models\ImageLibrary\ImageAsset;
use App\Models\ImageLibrary\ImageReviewLogEntry;
use App\Services\ImageLibrary\ImageReviewService;
use App\Services\ImageLibrary\Review\AiReviewPolicy;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Apply AI reviewers' answers to queued Image Library pictures: write the descriptions and keywords, then approve, reject or hold.
 *
 *   php artisan image-library:apply-ai-review <dir>            # dry run: shows what would happen, writes nothing
 *   php artisan image-library:apply-ai-review <dir> --apply
 *
 * <dir> holds resultA_*.json (reviewer A: describes and grades) and resultB_*.json (reviewer B: grades again, checks A's alt text). Both
 * are written by reviewers who LOOKED at each picture; see docs/image-library/tools/AI_REVIEW_INSTRUCTIONS.md. The rules that turn two
 * reviews into a decision are AiReviewPolicy.
 *
 * THIS IS NOT A TEACHER'S REVIEW and the library never says it is. Approved pictures are marked `ai_checked`, their history entry has
 * no user and says so, and their licence stays `unverified`. Every decision is written to <dir>/applied.json, so what the AI did can be
 * audited and, if the owner changes their mind, undone: the `approved` entries with no user are exactly these.
 *
 * A picture that is rejected keeps no description (it would only be noise); an approved or held one gets its description and keywords,
 * in English, Hindi and Gujarati, so it can be found by any of them.
 */
class ApplyAiReviewCommand extends Command
{
    protected $signature = 'image-library:apply-ai-review
        {dir : folder holding resultA_*.json and resultB_*.json}
        {--reconsider : also take another look at pictures the AI itself rejected earlier (never a person\'s rejection)}
        {--apply : actually write (default is a dry run)}';

    protected $description = 'Apply AI reviewers\' descriptions and decisions to queued Image Library pictures (AI-checked, never teacher-verified)';

    private const MODEL = 'claude-ai-review';
    private const PROMPT_VERSION = 'ai-review-1';

    public function handle(ImageReviewService $review): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/\\');
        $a = $this->load("$dir/resultA_*.json");
        $b = $this->load("$dir/resultB_*.json");
        if ($a === []) {
            $this->error("No resultA_*.json found in {$dir}.");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $platform = (int) config('image_library.platform_tenant', 1);
        $this->info(($apply ? '' : '[dry run] ') . sprintf('%d picture(s) reviewed by A, %d by B.', count($a), count($b)));

        $tally = [];
        $why = [];
        $log = [];

        foreach ($a + array_diff_key($b, $a) as $id => $_) {
            $asset = ImageAsset::where('sub_institute_id', $platform)->find($id);
            $reopen = $asset !== null && $this->option('reconsider') && $this->rejectedByAi($asset);
            if ($asset === null || ($asset->status !== ImageAsset::STATUS_CANDIDATE && !$reopen)) {
                $tally['skipped (no longer a candidate)'] = ($tally['skipped (no longer a candidate)'] ?? 0) + 1;
                continue;
            }

            $decision = AiReviewPolicy::decide($a[$id] ?? null, $b[$id] ?? null);
            $action = $decision['action'];
            $outcome = $action;

            if ($reopen) {
                // An AI rejection is overturned only when the rules, as they stand now, would not reject it again.
                if ($action === AiReviewPolicy::REJECT) {
                    $tally['still rejected'] = ($tally['still rejected'] ?? 0) + 1;
                    continue;
                }
                if ($apply) {
                    $review->reopen($asset, null, 'The rules were corrected and this AI rejection no longer stands: ' . implode('; ', $decision['reasons'] ?: ['reconsidered']));
                    $asset->refresh();
                }
            }

            if ($apply) {
                $outcome = $this->perform($review, $asset, $action, $decision, $a[$id] ?? [], $b[$id] ?? []);
            }
            if ($reopen) {
                $outcome .= ' (reconsidered)';
            }

            $tally[$outcome] = ($tally[$outcome] ?? 0) + 1;
            foreach ($decision['reasons'] as $reason) {
                $why[$outcome][$reason] = ($why[$outcome][$reason] ?? 0) + 1;
            }
            $log[] = ['id' => (int) $id, 'decision' => $action, 'outcome' => $outcome, 'reasons' => $decision['reasons'], 'confidence' => $decision['confidence']];
        }

        ksort($tally);
        foreach ($tally as $name => $n) {
            $this->line(sprintf('  %-34s %d', $name, $n));
        }
        foreach ($why as $name => $reasons) {
            arsort($reasons);
            $this->line(sprintf('  why %s: %s', $name, implode('; ', array_map(fn ($r, $n) => "{$r} x{$n}", array_keys(array_slice($reasons, 0, 6, true)), array_slice($reasons, 0, 6, true)))));
        }

        if ($apply) {
            file_put_contents("$dir/applied.json", json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->info("Every decision is recorded in {$dir}/applied.json.");
        } else {
            $this->line('Nothing was written. Add --apply to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * @param array{action:string,reasons:array<int,string>,confidence:float} $decision
     * @param array<string,mixed> $a
     * @param array<string,mixed> $b
     */
    private function perform(ImageReviewService $review, ImageAsset $asset, string $action, array $decision, array $a, array $b): string
    {
        $reasons = implode('; ', $decision['reasons']);

        switch ($action) {
            case AiReviewPolicy::REJECT:
                $review->reject($asset, null, mb_substr('AI review: ' . $reasons . '. A person can overrule this.', 0, 1000));

                return 'rejected';

            case AiReviewPolicy::HOLD:
                $this->describe($review, $asset, $a, $b);
                ImageReviewLogEntry::create([
                    'asset_id' => $asset->id, 'user_id' => null, 'action' => 'ai_check', 'from_status' => $asset->status, 'to_status' => $asset->status,
                    'note' => mb_substr('AI review passed it but it is held for a person: ' . $reasons, 0, 1000),
                ]);

                return 'held for a person';

            case AiReviewPolicy::APPROVE:
                $this->describe($review, $asset, $a, $b);
                try {
                    $review->approveByAi(
                        $asset->refresh(), self::MODEL, self::PROMPT_VERSION, $decision['confidence'],
                        sprintf('Approved on two AI reviews (grades %d and %d). Not a teacher\'s review; the licence has not been confirmed by a person.', (int) ($a['grade'] ?? 0), (int) ($b['grade'] ?? 0)),
                    );

                    return 'approved (AI-checked)';
                } catch (InvalidArgumentException $e) {
                    ImageReviewLogEntry::create([
                        'asset_id' => $asset->id, 'user_id' => null, 'action' => 'ai_check', 'from_status' => $asset->status, 'to_status' => $asset->status,
                        'note' => mb_substr('Two AI reviews passed it, but it cannot be listed: ' . $e->getMessage(), 0, 1000),
                    ]);

                    return 'passed but not listable';
                }

            default:
                return $action;
        }
    }

    /** Write the reviewer's description and keywords onto the picture, keeping what the importer already recorded. */
    private function describe(ImageReviewService $review, ImageAsset $asset, array $a, array $b): void
    {
        $alt = trim((string) ($b['alt_text_fix'] ?? '')) !== '' && ($b['alt_text_ok'] ?? true) === false ? $b['alt_text_fix'] : ($a['alt_text'] ?? '');
        $existingLong = trim((string) $asset->long_description);
        $newLong = trim((string) ($a['long_description'] ?? ''));

        $review->update($asset, array_filter([
            'alt_text' => mb_substr(trim((string) $alt), 0, 500),
            // A printed caption (NCERT) is authoritative and stays; otherwise the reviewer's short title is used.
            'caption' => trim((string) $asset->caption) !== '' ? null : mb_substr(trim((string) ($a['caption'] ?? '')), 0, 255),
            'teaches' => trim((string) ($a['teaches'] ?? '')),
            // The importer's provenance sentence (book, page, watermark note) is kept and the reviewer's description follows it.
            'long_description' => trim($existingLong . ' ' . $newLong),
            'keywords_en' => $this->merge((array) $asset->keywords_en, (array) ($a['keywords_en'] ?? [])),
            'synonyms' => $this->merge((array) $asset->synonyms, (array) ($a['synonyms'] ?? [])),
            'keywords_i18n' => array_filter([
                'hi' => $this->merge((array) ($asset->keywords_i18n['hi'] ?? []), (array) ($a['keywords_hi'] ?? [])),
                'gu' => $this->merge((array) ($asset->keywords_i18n['gu'] ?? []), (array) ($a['keywords_gu'] ?? [])),
            ]),
            'image_type' => $a['image_type'] ?? null,
            'style' => $a['style'] ?? null,
            'has_text' => isset($a['has_text']) ? (bool) $a['has_text'] : null,
            'label_langs' => array_values(array_filter((array) ($a['label_langs'] ?? []), 'is_string')),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []), null);
    }

    /**
     * @param array<int,mixed> $old
     * @param array<int,mixed> $new
     *
     * @return array<int,string>
     */
    private function merge(array $old, array $new): array
    {
        $out = [];
        foreach (array_merge($old, $new) as $word) {
            $word = is_scalar($word) ? trim((string) $word) : '';
            if ($word !== '' && !in_array(mb_strtolower($word), array_map('mb_strtolower', $out), true)) {
                $out[] = mb_substr($word, 0, 80);
            }
        }

        return array_slice($out, 0, 30);
    }

    /** True only when the picture is rejected AND the latest rejection was the AI's: a history entry with no user and an "AI review:" note. */
    private function rejectedByAi(ImageAsset $asset): bool
    {
        if ($asset->status !== ImageAsset::STATUS_REJECTED) {
            return false;
        }
        $last = ImageReviewLogEntry::where('asset_id', $asset->id)->where('action', 'rejected')->orderByDesc('id')->first();

        return $last !== null && $last->user_id === null && str_starts_with((string) $last->note, 'AI review:');
    }

    /** @return array<int,array<string,mixed>> reviews keyed by picture id */
    private function load(string $pattern): array
    {
        $out = [];
        foreach (glob($pattern) ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true) ?: [] as $row) {
                if (isset($row['id'])) {
                    $out[(int) $row['id']] = $row;
                }
            }
        }

        return $out;
    }
}
