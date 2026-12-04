<?php

namespace App\Services\Lms;

use App\Services\QuestionGeneration\QuestionFormatRegistry;
use App\Services\QuestionGenerationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Brings ONE chapter up to its target number of valid questions in the Question Master (`lms_question_master`).
 *
 * It writes nothing itself. Every question is produced, checked and saved by QuestionGenerationService, the generator behind the
 * Question Bank's "Generate" and the same one the Add Question form's formats come from: the formats are the generatable entries of
 * `question_type_catalog` (multiple choice, true/false, fill in the blank, match the following, short / long answer ...), the rows
 * are validated against the format they were asked for, de-duplicated against what the concept already has, tenant-checked, and
 * stored with their options, answers and Bloom / difficulty / marks exactly as a manually added or bank-generated question is.
 *
 * What this adds is only the planning around it:
 *   1. COUNT   the chapter's valid questions already stored (never trusting a number kept elsewhere);
 *   2. PLAN    how many to add per concept: only the shortfall to the target, given first to the concepts with the fewest questions,
 *              plus the coverage floor (every concept of the chapter has at least some);
 *   3. ASK     the generator concept by concept, mixing the formats the chapter has least of;
 *   4. CHECK   that what was stored belongs to this chapter, subject and standard, then COUNT AGAIN. A shortfall left by duplicates or
 *              rejected rows gets another, smaller pass.
 *
 * A chapter already at its target (and with every concept covered) is left alone, and a run that stops early is finished by the next
 * one, which counts again and generates only the remainder.
 */
final class ChapterQuestionBankFiller
{
    /** Where the run's live progress is kept for the AI Stack screen (read-only there). */
    public static function progressKey(int $tenant, int $chapterId): string
    {
        return "assessment-fill:{$tenant}:{$chapterId}";
    }

    /**
     * How many questions each concept should be given. Pure: the same counts always give the same plan.
     *
     * The shortfall to $target is shared out one question at a time to whichever concept currently has the fewest (ties: lowest id),
     * so coverage evens out instead of piling onto one concept. A concept below $minPerConcept is raised to it first, and that floor
     * is honoured even when the chapter total is already met.
     *
     * @param array<int,int> $conceptCounts concept id => valid questions it already has
     * @param int $existingValid valid questions the chapter already has in all (including ones with no concept)
     * @return array<int,int> concept id => questions to generate (concepts that need none are left out)
     */
    public static function plan(array $conceptCounts, int $existingValid, int $target, int $minPerConcept): array
    {
        if ($conceptCounts === []) {
            return [];
        }
        ksort($conceptCounts);

        $alloc = [];
        foreach ($conceptCounts as $id => $count) {
            $alloc[$id] = max(0, $minPerConcept - $count);
        }
        $floor = array_sum($alloc);
        $remaining = max(max(0, $target - $existingValid), $floor) - $floor;

        while ($remaining > 0) {
            $pick = null;
            $least = null;
            foreach ($conceptCounts as $id => $count) {
                $level = $count + $alloc[$id];
                if ($least === null || $level < $least) {
                    $least = $level;
                    $pick = $id;
                }
            }
            $alloc[$pick]++;
            $remaining--;
        }

        return array_filter($alloc, fn (int $n) => $n > 0);
    }

    // ---------------------------------------------------------------------
    // Counting (always from the table)

    /** A stored question that counts: published, not deleted, has a stem, and has an answer (a correct option, a model answer or linked H5P content). */
    private function validQuery(int $chapterId): \Illuminate\Database\Query\Builder
    {
        return $this->validBase()->where('q.chapter_id', $chapterId);
    }

    /** The rule that makes a stored question count, for any chapter: the one definition every count and list is built on. */
    private function validBase(): \Illuminate\Database\Query\Builder
    {
        $q = DB::table('lms_question_master as q')->where('q.status', 1);

        if ($this->hasColumn('deleted_at')) {
            $q->whereNull('q.deleted_at');
        }

        return $q
            ->whereRaw("CHAR_LENGTH(TRIM(COALESCE(q.question_title, ''))) >= 8")
            ->where(function ($w) {
                $w->where(fn ($a) => $a->whereNotNull('q.answer')->where('q.answer', '<>', ''))
                    ->orWhereNotNull('q.h5p_content_id')
                    ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('answer_master as a')->whereColumn('a.question_id', 'q.id')->where('a.correct_answer', 1));
            });
    }

    public function validCount(int $chapterId): int
    {
        return (int) $this->validQuery($chapterId)->count();
    }

    /**
     * Valid questions for many chapters in ONE grouped query, by the same rule as validCount(): what a dashboard shows for a chapter is
     * exactly what decides whether a paper can be made from it.
     *
     * @param list<int> $chapterIds
     * @return array<int,int> chapter id => valid questions (chapters with none are absent)
     */
    public function validCountsForChapters(array $chapterIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $chapterIds))), 1000) as $chunk) {
            foreach ($this->validBase()->whereIn('q.chapter_id', $chunk)->selectRaw('q.chapter_id as cid, COUNT(*) as n')->groupBy('q.chapter_id')->get() as $r) {
                $out[(int) $r->cid] = (int) $r->n;
            }
        }

        return $out;
    }

    /**
     * Whether this chapter still needs questions, judged from what is stored right now: fewer valid questions than the target, or a
     * concept below the coverage floor. Two cheap counts, no model call.
     *
     * @return array{needs:bool,valid:int,target:int,to_generate:int}
     */
    public function shortfall(int $tenant, int $chapterId): array
    {
        $target = (int) config('assessment_bank.target_per_chapter', 100);
        $valid = $this->validCount($chapterId);
        $plan = self::plan(array_map(fn ($c) => $c['count'], $this->concepts($tenant, $chapterId)), $valid, $target, (int) config('assessment_bank.min_per_concept', 1));

        return ['needs' => $plan !== [], 'valid' => $valid, 'target' => $target, 'to_generate' => array_sum($plan)];
    }

    /**
     * The chapter's valid questions as the paper-making step lists them for selection: the same rule that counts them (validQuery), so
     * a question is offered for a paper exactly when it counts towards the 100.
     *
     * @return list<array{id:int,question:string,format_code:?string,format_label:?string,marks:int,bloom:?string,difficulty:?string,dok:?string,concept_id:?int,concept:?string,option_count:int}>
     */
    public function questionPool(int $tenant, int $chapterId): array
    {
        $rows = $this->validQuery($chapterId)
            ->leftJoin('lms_concept as lc', 'lc.id', '=', 'q.concept_id')
            ->orderBy('q.concept_id')->orderBy('q.id')
            ->get(['q.id', 'q.question_title', 'q.points', 'q.g_bloom', 'q.g_difficulty', 'q.g_dok', 'q.concept_id', 'lc.name as concept_name',
                DB::raw('COALESCE(q.question_format_code, q.g_qtype_code) as format_code')]);

        $labels = DB::table('question_type_catalog')->pluck('label', 'code');
        $optionCounts = DB::table('answer_master')->whereIn('question_id', $rows->pluck('id'))
            ->selectRaw('question_id, COUNT(*) as n')->groupBy('question_id')->pluck('n', 'question_id');

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'question' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $r->question_title), ENT_QUOTES, 'UTF-8')) ?? ''),
            'format_code' => $r->format_code !== null && $r->format_code !== '' ? (string) $r->format_code : null,
            'format_label' => $labels[$r->format_code] ?? null,
            'marks' => max(1, (int) $r->points),
            'bloom' => $r->g_bloom !== null ? (string) $r->g_bloom : null,
            'difficulty' => $r->g_difficulty !== null ? (string) $r->g_difficulty : null,
            'dok' => $r->g_dok !== null ? (string) $r->g_dok : null,
            'concept_id' => $r->concept_id !== null ? (int) $r->concept_id : null,
            'concept' => $r->concept_name !== null ? (string) $r->concept_name : null,
            'option_count' => (int) ($optionCounts[$r->id] ?? 0),
        ])->all();
    }

    /** @return array<int,array{name:string,count:int}> concept id => its name and how many valid questions it has */
    public function concepts(int $tenant, int $chapterId): array
    {
        $rows = DB::table('lms_concept')->where('chapter_id', $chapterId)->where('sub_institute_id', $tenant)->orderBy('id')->get(['id', 'name']);
        $counts = $this->validQuery($chapterId)->whereNotNull('q.concept_id')
            ->selectRaw('q.concept_id as cid, COUNT(*) as n')->groupBy('q.concept_id')->get()->pluck('n', 'cid');

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = ['name' => (string) $r->name, 'count' => (int) ($counts[$r->id] ?? 0)];
        }

        return $out;
    }

    /** @return array<string,int> format code => valid questions of it already in the chapter */
    public function formatCounts(int $chapterId): array
    {
        $rows = $this->validQuery($chapterId)->selectRaw('COALESCE(q.question_format_code, q.g_qtype_code) as code, COUNT(*) as n')->groupBy('code')->get();
        $out = [];
        foreach ($rows as $r) {
            if ($r->code !== null && $r->code !== '') {
                $out[(string) $r->code] = (int) $r->n;
            }
        }

        return $out;
    }

    private function hasColumn(string $column): bool
    {
        static $known = [];

        return $known[$column] ??= Schema::hasColumn('lms_question_master', $column);
    }

    // ---------------------------------------------------------------------

    /**
     * Top the chapter up. Safe to repeat: it counts first, so a finished chapter costs one query and no model call.
     *
     * @param \Closure|null $observer called with 'before' / 'after' around every generator call (the run's heartbeat)
     * @return array<string,mixed> target, valid_before, valid_after, generated, complete, message ...
     *
     * @throws RuntimeException when the chapter does not belong to this school, or stored rows turn out to be filed under the wrong chapter
     */
    public function fill(int $tenant, int $chapterId, ?int $userId, ?\Closure $observer = null, ?int $maxSeconds = null): array
    {
        $chapter = DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)->first(['id', 'chapter_name', 'standard_id', 'subject_id']);
        if ($chapter === null) {
            throw new RuntimeException('The chapter was not found for this school.');
        }

        $target = (int) config('assessment_bank.target_per_chapter', 100);
        $floor = (int) config('assessment_bank.min_per_concept', 1);
        $maxFormats = (int) config('assessment_bank.max_formats_per_call', 3);
        $maxFailed = (int) config('assessment_bank.max_failed_calls', 5);
        // $maxSeconds: a run started from a web request stops starting new generator calls after this long; the next run finishes the rest.
        $deadline = time() + ($maxSeconds ?? (int) config('assessment_bank.max_seconds', 3000));
        $startedAt = time();

        $service = app(QuestionGenerationService::class)->forInstitute($tenant);
        $service->quietReasoning = true; // many questions per call: do not let a thinking model use up its answer budget reasoning
        $formats = array_values(array_filter(array_map(
            fn ($f) => is_array($f) ? ($f['code'] ?? null) : (is_object($f) ? ($f->code ?? null) : (is_string($f) ? $f : null)),
            $service->formats()->generatable()
        )));
        if ($formats === []) {
            throw new RuntimeException('No question format is available to generate with.');
        }

        $validBefore = $this->validCount($chapterId);
        $formatCounts = $this->formatCounts($chapterId);
        $generated = $duplicates = $invalid = $calls = $failedInARow = 0;
        $errors = [];
        $formatFailures = [];
        $stopped = null;
        $passes = 0;

        for ($pass = 1; $pass <= (int) config('assessment_bank.max_passes', 3); $pass++) {
            $concepts = $this->concepts($tenant, $chapterId);
            $valid = $this->validCount($chapterId);
            $plan = self::plan(array_map(fn ($c) => $c['count'], $concepts), $valid, $target, $floor);
            if ($plan === []) {
                break;
            }
            $passes = $pass;
            $planned = array_sum($plan);
            $producedThisPass = 0;

            foreach ($plan as $conceptId => $need) {
                while ($need > 0) {
                    if (time() >= $deadline) {
                        $stopped = 'time';
                        break 3;
                    }
                    $available = array_values(array_diff($formats, array_keys(array_filter($formatFailures, fn ($n) => $n >= 2))));
                    if ($available === []) {
                        $stopped = 'formats';
                        break 3;
                    }

                    $chunk = min($need, QuestionFormatRegistry::MAX_QUESTIONS);
                    $codes = $this->pickFormats($available, $formatCounts, min($chunk, $maxFormats));

                    $this->remember($tenant, $chapterId, [
                        'target' => $target, 'valid' => $valid + $producedThisPass, 'generated' => $generated, 'to_generate' => $generated + $planned - $producedThisPass,
                        'concept' => $concepts[$conceptId]['name'] ?? null, 'formats' => $codes, 'pass' => $pass, 'started_at' => $startedAt,
                    ]);

                    $payload = [
                        'concept_id' => $conceptId,
                        'chapter_id' => (int) $chapter->id,
                        'subject_id' => (int) $chapter->subject_id,
                        'standard_id' => (int) $chapter->standard_id,
                        'sub_institute_id' => $tenant,
                        'created_by' => (int) ($userId ?? 0),
                        'total_questions' => $chunk,
                    ] + (count($codes) === 1 ? ['question_format_code' => $codes[0]] : ['question_format_codes' => $codes]);

                    $observer?->__invoke('before');
                    try {
                        $result = $service->generate($payload);
                    } catch (Throwable $e) {
                        $result = ['status' => false, 'message' => $e->getMessage()];
                    } finally {
                        $observer?->__invoke('after');
                    }
                    $calls++;

                    if (! ($result['status'] ?? false)) {
                        if (($result['code'] ?? null) === 'forbidden') {
                            throw new RuntimeException((string) ($result['message'] ?? 'The concept does not belong to this school.'));
                        }
                        $failedInARow++;
                        $errors[] = (string) ($result['message'] ?? 'The generator returned no questions.');
                        foreach ($codes as $code) {
                            $formatFailures[$code] = ($formatFailures[$code] ?? 0) + 1;
                        }
                        // Cannot be fixed by asking again for the same concept: move on to the next one.
                        $need = 0;
                        if ($failedInARow >= $maxFailed) {
                            $stopped = 'failures';
                            break 3;
                        }
                        continue;
                    }

                    $data = (array) ($result['data'] ?? []);
                    $inserted = (int) ($data['inserted'] ?? 0);
                    $this->assertFiledUnderChapter((array) ($data['question_ids'] ?? []), $chapter);

                    $duplicates += (int) ($data['skipped_duplicate'] ?? 0);
                    $invalid += (int) ($data['skipped_invalid'] ?? 0);
                    $generated += $inserted;
                    $producedThisPass += $inserted;
                    // A single-format call reports no per-format breakdown; what it stored is all of that one format.
                    if (count($codes) === 1) {
                        $formatCounts[$codes[0]] = ($formatCounts[$codes[0]] ?? 0) + $inserted;
                    }
                    foreach ((array) ($data['formats'] ?? []) as $entry) {
                        $code = (string) ($entry['question_format_code'] ?? '');
                        if ($code !== '') {
                            $formatCounts[$code] = ($formatCounts[$code] ?? 0) + (int) ($entry['inserted'] ?? 0);
                            if ((int) ($entry['inserted'] ?? 0) === 0 && ! ($entry['status'] ?? true)) {
                                $formatFailures[$code] = ($formatFailures[$code] ?? 0) + 1;
                            }
                        }
                    }

                    if ($inserted > 0) {
                        $failedInARow = 0;
                    } else {
                        $failedInARow++;
                        $errors[] = (string) ($result['message'] ?? 'No new question was stored.');
                        if ($failedInARow >= $maxFailed) {
                            $stopped = 'failures';
                            break 3;
                        }
                    }
                    // A concept asked for 5 and given 3 is not asked again in this pass: the next pass counts and plans the rest.
                    $need = 0;
                }
            }

            if ($producedThisPass === 0) {
                break;
            }
        }

        $validAfter = $this->validCount($chapterId);
        $concepts = $this->concepts($tenant, $chapterId);
        $below = array_values(array_map(fn ($c) => $c['name'], array_filter($concepts, fn ($c) => $c['count'] < $floor)));
        $complete = $validAfter >= $target && $below === [];

        $this->remember($tenant, $chapterId, [
            'target' => $target, 'valid' => $validAfter, 'generated' => $generated, 'to_generate' => $generated, 'concept' => null, 'formats' => [],
            'pass' => $passes, 'started_at' => $startedAt, 'done' => true,
        ]);

        $report = [
            'target' => $target,
            'valid_before' => $validBefore,
            'valid_after' => $validAfter,
            'generated' => $generated,
            'skipped_duplicate' => $duplicates,
            'skipped_invalid' => $invalid,
            'generator_calls' => $calls,
            'passes' => $passes,
            'concepts' => count($concepts),
            'concepts_below_floor' => $below,
            'complete' => $complete,
            'stopped' => $stopped,
            'errors' => array_slice(array_values(array_unique($errors)), 0, 5),
        ];
        $report['message'] = $this->message($report);

        if (! $complete) {
            Log::warning('Chapter question bank top-up incomplete', ['chapter_id' => $chapterId, 'tenant' => $tenant] + $report);
        }

        return $report;
    }

    /** @param array<string,mixed> $r */
    private function message(array $r): string
    {
        if ($r['complete']) {
            return $r['generated'] > 0
                ? "The Question Master now has {$r['valid_after']} valid questions for this chapter ({$r['generated']} generated now)."
                : "The Question Master already has {$r['valid_after']} valid questions for this chapter; nothing needed generating.";
        }

        $why = match ($r['stopped']) {
            'time' => 'The time allowed for one run ran out.',
            'failures' => 'The generator kept returning nothing.',
            'formats' => 'No question format could be generated.',
            default => 'Duplicates and rejected questions left a shortfall.',
        };
        $uncovered = $r['concepts_below_floor'] !== [] ? ' Concepts still without a question: ' . implode(', ', array_slice($r['concepts_below_floor'], 0, 5)) . '.' : '';

        return "The Question Master has {$r['valid_after']} of {$r['target']} valid questions for this chapter ({$r['generated']} generated in this run). {$why}"
            . ($r['errors'] !== [] ? ' Last problem: ' . $r['errors'][0] : '') . $uncovered . ' Run it again to generate only what is still missing.';
    }

    /** The $count formats the chapter has least of (ties keep the catalogue's order). @param list<string> $available @param array<string,int> $counts @return list<string> */
    private function pickFormats(array $available, array $counts, int $count): array
    {
        $order = array_flip($available);
        usort($available, fn (string $a, string $b) => [$counts[$a] ?? 0, $order[$a]] <=> [$counts[$b] ?? 0, $order[$b]]);

        return array_slice($available, 0, max(1, $count));
    }

    /**
     * What was just stored must belong to this chapter, subject and standard. The generator pins the concept to them, so this should
     * never fire; if it does, the run stops rather than leave questions filed under the wrong place.
     *
     * @param array<int,mixed> $ids
     */
    public function assertFiledUnderChapter(array $ids, object $chapter): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return;
        }
        $wrong = DB::table('lms_question_master')->whereIn('id', $ids)->where(function ($q) use ($chapter) {
            $q->where('chapter_id', '<>', (int) $chapter->id)->orWhere('subject_id', '<>', (int) $chapter->subject_id)->orWhere('standard_id', '<>', (int) $chapter->standard_id);
        })->pluck('id')->all();

        if ($wrong !== []) {
            throw new RuntimeException('Generated question(s) ' . implode(', ', array_slice($wrong, 0, 5)) . ' were filed under a different chapter, subject or standard than the chapter being filled. The run was stopped.');
        }
    }

    /** @param array<string,mixed> $progress */
    private function remember(int $tenant, int $chapterId, array $progress): void
    {
        try {
            Cache::put(self::progressKey($tenant, $chapterId), $progress + ['updated_at' => time()], 21600);
        } catch (Throwable) {
        }
    }
}
