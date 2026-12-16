<?php

namespace App\Console\Commands\LMS;

use App\Models\ImageLibrary\ImageTopicBrief;
use App\Services\ImageLibrary\Review\BriefTermCheck;
use Illuminate\Console\Command;

/**
 * Apply reviewed Hindi and Gujarati search terms to the topic briefs, in the database AND in the CSV files they were imported from.
 *
 *   php artisan image-library:apply-brief-review <dir>            # dry run
 *   php artisan image-library:apply-brief-review <dir> --apply
 *
 * <dir> holds resultBrief_*.json: for each topic, the reviewer's final `hi_terms` and `gu_terms` and a status (ok | fixed | trimmed | unsure).
 * The reviewer was an AI, not a native speaker; the owner has none to ask. So every term also passes BriefTermCheck, which is objective: a
 * Hindi term must be Devanagari and a Gujarati term Gujarati script, no English mixed in, a short phrase. A term failing it is dropped
 * whatever the reviewer said.
 *
 * A wrong term is worse than a missing one, so a term the reviewer removed stays removed. The one exception: a reviewer that says "ok",
 * "fixed" or "trimmed" yet returns NO terms for a language has probably glitched, so that language keeps what it had.
 *
 * WHY THE CSV FILES TOO. docs/image-library/briefs/std-10/*.csv is what `image-library:import-briefs` reads. A later re-import from the
 * old files would silently put the uncorrected terms back, so they are rewritten with the corrected ones.
 *
 * Only hi_terms and gu_terms change. review_status is left as it is: the English search phrases have not been checked by anyone.
 */
class ApplyBriefReviewCommand extends Command
{
    protected $signature = 'image-library:apply-brief-review
        {dir : folder holding resultBrief_*.json}
        {--csv-dir= : the brief CSV folder (default docs/image-library/briefs/std-10)}
        {--apply : actually write (default is a dry run)}';

    protected $description = 'Apply reviewed Hindi and Gujarati terms to the topic briefs and their CSV files (script-checked; AI-reviewed, not native-speaker-reviewed)';

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/\\');
        $csvDir = rtrim((string) ($this->option('csv-dir') ?: base_path('docs/image-library/briefs/std-10')), '/\\');
        $apply = (bool) $this->option('apply');
        $platform = (int) config('image_library.platform_tenant', 1);

        $results = [];
        foreach (glob("$dir/resultBrief_*.json") ?: [] as $file) {
            foreach (json_decode((string) file_get_contents($file), true) ?: [] as $row) {
                if (isset($row['topic_id'])) {
                    $results[(int) $row['topic_id']] = $row;
                }
            }
        }
        if ($results === []) {
            $this->error("No resultBrief_*.json found in {$dir}.");

            return self::FAILURE;
        }

        $this->info(($apply ? '' : '[dry run] ') . sprintf('%d topic(s) reviewed.', count($results)));

        $tally = ['unchanged' => 0, 'changed' => 0, 'not found' => 0];
        $status = [];
        $dropped = ['hi' => 0, 'gu' => 0];
        $kept = ['hi' => 0, 'gu' => 0];
        $final = [];

        foreach ($results as $id => $r) {
            $brief = ImageTopicBrief::where('sub_institute_id', $platform)->where('topic_id', $id)->first();
            if ($brief === null) {
                $tally['not found']++;
                continue;
            }
            $st = (string) ($r['status'] ?? '?');
            $status[$st] = ($status[$st] ?? 0) + 1;

            $new = [];
            foreach (['hi' => BriefTermCheck::HINDI, 'gu' => BriefTermCheck::GUJARATI] as $lang => $script) {
                $given = array_values(array_filter((array) ($r["{$lang}_terms"] ?? []), 'is_scalar'));
                $clean = BriefTermCheck::clean($given, $script);
                $dropped[$lang] += count($given) - count($clean);

                $old = (array) $brief->{"{$lang}_terms"};
                // A reviewer that says it checked the topic but returns nothing has probably glitched: keep what the language had.
                if ($clean === [] && $st !== 'unsure') {
                    $clean = $old;
                    $kept[$lang]++;
                }
                $new[$lang] = $clean;
            }

            $final[$id] = $new;
            if ($new['hi'] === array_values((array) $brief->hi_terms) && $new['gu'] === array_values((array) $brief->gu_terms)) {
                $tally['unchanged']++;
                continue;
            }
            $tally['changed']++;

            if ($apply) {
                $brief->hi_terms = $new['hi'];
                $brief->gu_terms = $new['gu'];
                $brief->save();
            }
        }

        foreach ($tally as $name => $n) {
            $this->line(sprintf('  %-12s %d', $name, $n));
        }
        ksort($status);
        $this->line('  reviewer status: ' . json_encode($status));
        $this->line(sprintf('  terms dropped by the script check: Hindi %d, Gujarati %d', $dropped['hi'], $dropped['gu']));
        $this->line(sprintf('  languages kept as they were (reviewer returned none): Hindi %d, Gujarati %d', $kept['hi'], $kept['gu']));

        if ($apply) {
            $this->info(sprintf('%d CSV row(s) rewritten in %s.', $this->rewriteCsv($csvDir, $final), $csvDir));
            Cache()->forget('image_library.briefs.v1');
        } else {
            $this->line('Nothing was written. Add --apply to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * @param array<int,array{hi:array<int,string>,gu:array<int,string>}> $final
     */
    private function rewriteCsv(string $dir, array $final): int
    {
        $rewritten = 0;
        foreach (glob("$dir/*.csv") ?: [] as $file) {
            $in = fopen($file, 'r');
            $header = fgetcsv($in);
            $rows = [];
            $touched = false;
            while (($row = fgetcsv($in)) !== false) {
                $r = array_combine($header, array_pad($row, count($header), ''));
                $id = (int) ($r['topic_id'] ?? 0);
                if (isset($final[$id])) {
                    $r['hi_terms'] = implode(' | ', $final[$id]['hi']);
                    $r['gu_terms'] = implode(' | ', $final[$id]['gu']);
                    $touched = true;
                    $rewritten++;
                }
                $rows[] = $r;
            }
            fclose($in);

            if ($touched) {
                $out = fopen($file, 'w');
                fputcsv($out, $header);
                foreach ($rows as $r) {
                    fputcsv($out, array_values($r));
                }
                fclose($out);
            }
        }

        return $rewritten;
    }
}
