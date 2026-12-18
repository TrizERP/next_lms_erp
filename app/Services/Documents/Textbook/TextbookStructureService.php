<?php

namespace App\Services\Documents\Textbook;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentAuditService;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\PdfMarkdownPages;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Glue for the textbook pipeline: builds the proposal after the PDF engine, keeps it and the reviewer's edits as
 * private artifacts, assembles the review, approves and stores, and answers the list and tree endpoints.
 *
 * `textbook_status` on the extraction row:
 *   structuring        the proposal is being built (see textbook_stage)
 *   awaiting_review    proposal ready; nothing stored
 *   partially_stored   some chapters or items are stored; others remain unstored
 *   changes_pending    stored chapters/items have saved edits waiting to be synced to DB
 *   storing            approval is writing
 *   stored             all included chapters and their items are stored and synced
 *   store_failed       approval failed, nothing saved, edits kept
 *   structure_failed   the proposal could not be built (the extraction itself is kept)
 */
final class TextbookStructureService
{
    private const MAX_NAME = 245;
    private const MAX_CONCEPT_NAME = 191;
    private const MAX_TEXT = 4000;

    public function __construct(
        private readonly TextbookStructureBuilder $builder = new TextbookStructureBuilder(),
        private readonly TextbookReviewAssembler $assembler = new TextbookReviewAssembler(),
        private readonly TextbookPersistenceService $persistence = new TextbookPersistenceService(),
        private readonly TextbookIntelligenceService $intelligence = new TextbookIntelligenceService(),
    ) {
    }

    // ------------------------------------------------------------------ build (after the engine)

    /** @param array<string,mixed> $engine decoded pdf-engine result */
    public function buildAndStore(DocumentMaster $doc, ?DocumentPdfExtraction $rec, array $engine, DocumentStorageService $storage): void
    {
        if ($rec === null) {
            return;
        }
        // Reading again an already reviewed or stored textbook: remember what it had so its edits and stored counts carry over.
        $from = is_array($rec->textbook_summary) ? ($rec->textbook_summary['rebuild_from'] ?? null) : null;
        $fromSummary = is_array($from['summary'] ?? null) ? $from['summary'] : null;
        $preservedTarget = is_array($rec->textbook_summary['target'] ?? null)
            ? $rec->textbook_summary['target']
            : (is_array($fromSummary['target'] ?? null)
                ? $fromSummary['target']
                : (is_array($from['target'] ?? null) ? $from['target'] : null));
        $old = ['proposal' => null, 'edits' => []];
        if (is_array($from) && $rec->structure_storage_path) {
            try {
                $old = ['proposal' => $this->loadProposal($rec, $storage), 'edits' => $this->loadEdits($rec, $storage)];
            } catch (Throwable) {
                // an unreadable old structure only means there is nothing to carry over
            }
        }
        try {
            $rec->forceFill(['textbook_status' => 'structuring', 'textbook_stage' => 'extracting_topics'])->save();
            $singleChapterId = (int) ($rec->single_chapter_id ?? 0);
            $singleChapterName = $singleChapterId > 0
                ? (string) DB::table('chapter_master')->where('id', $singleChapterId)->where('sub_institute_id', $doc->sub_institute_id)->value('chapter_name')
                : '';
            $proposal = $this->builder->build($engine, [
                'title' => (string) $doc->title,
                'single_chapter_id' => $singleChapterId ?: null,
                'single_chapter_name' => $singleChapterName,
                'on_phase' => function (string $phase) use ($rec): void {
                $stage = ['chapters' => 'extracting_topics', 'topics' => 'extracting_topics', 'concepts' => 'extracting_concepts'][$phase] ?? null;
                if ($stage !== null) {
                    $rec->forceFill(['textbook_stage' => $stage])->save();
                }
            }]);
            $rec->forceFill(['textbook_stage' => 'matching_chapters'])->save();

            // SUBSTITUTE: one stray byte in a book of hundreds of pages must not fail the whole structure.
            $json = json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $path = sprintf('documents/extractions/%d/%d/v%d/%s/textbook-structure.json', $doc->sub_institute_id, $doc->id, $rec->version_number, $rec->job_uuid);
            $stored = $storage->putPrivate($path, $json);
            $summary = $this->summaryOfProposal($proposal);
            if ($rec->parent_document_id === null) {
                $targetMeta = is_array($preservedTarget) ? array_filter($preservedTarget, static fn ($v) => $v !== null && $v !== '') : [];
                if (empty($targetMeta['standard_id']) || empty($targetMeta['subject_id'])) {
                    $fromStored = $this->inferTargetFromStoredChapters($doc, $singleChapterId > 0 ? $singleChapterId : null);
                    $inferred = $this->inferTargetFromDocument($doc, $proposal);
                    $targetMeta = array_filter($targetMeta + $fromStored + $inferred, static fn ($v) => $v !== null && $v !== '');
                }
                if ($targetMeta !== []) {
                    $summary['target'] = $targetMeta;
                }
            }
            $prev = is_array($from) ? (array) ($from['summary'] ?? []) : [];
            $hadStored = is_array($from) && (
                in_array((string) ($from['status'] ?? ''), ['partially_stored', 'changes_pending', 'stored'], true)
                || ((int) ($prev['stored_topics'] ?? 0) + (int) ($prev['stored_concepts'] ?? 0) + (int) ($prev['stored'] ?? 0)) > 0
            );
            $rec->forceFill([
                'structure_storage_path' => $stored['storage_path'],
                'structure_sha256' => $stored['checksum_sha256'],
                'review_storage_path' => null,
                'review_sha256' => null,
                'textbook_status' => $hadStored ? 'partially_stored' : 'awaiting_review',
                'textbook_stage' => null,
                'textbook_stored_at' => is_array($from) ? ($from['stored_at'] ?? null) : null,
            ]);
            if (is_array($from) && is_array($old['proposal'])) {
                [$carried, $report] = $this->carryEdits($old['proposal'], $old['edits'], $proposal);
                // What the database holds is unchanged until the reviewer approves again; the stored counts stay visible meanwhile.
                foreach (['stored', 'stored_topics', 'stored_concepts', 'approved_topics', 'approved_concepts'] as $k) {
                    if (isset($prev[$k])) {
                        $summary[$k] = $prev[$k];
                    }
                }
                $summary['rebuild'] = $report + ['at' => now()->toIso8601String(), 'previous_status' => $from['status'] ?? null];
                $rec->forceFill(['textbook_summary' => $summary])->save();
                $this->writeEdits($doc, $rec, $storage, $carried);
                // Reconcile status & chapter-wise counts against live database records immediately (read-only on course tables).
                $rev = $this->review($doc, $storage);
                $this->refreshSummary($rec->fresh(), $rev['totals'], $rev['textbook_status']);
            } else {
                $rec->forceFill(['textbook_summary' => $summary])->save();
                if ($this->actualStoredByChapter($doc) !== []) {
                    $rev = $this->review($doc, $storage);
                    $this->refreshSummary($rec->fresh(), $rev['totals'], $rev['textbook_status']);
                }
            }
        } catch (Throwable $e) {
            report($e);
            if (is_array($from) && is_array($from['summary'] ?? null)) {
                // The previous review and stored state are untouched; only say that reading again did not work.
                $rec->forceFill([
                    'textbook_status' => (string) ($from['status'] ?? 'awaiting_review'), 'textbook_stage' => null,
                    'textbook_summary' => $from['summary'] + ['rebuild_error' => 'Reading the topics again failed; the earlier review is unchanged.'],
                    'textbook_stored_at' => $from['stored_at'] ?? null,
                ])->save();

                return;
            }
            $rec->forceFill([
                'textbook_status' => 'structure_failed',
                'textbook_stage' => null,
                'textbook_summary' => ['error' => 'The topics and concepts could not be read from this textbook.'],
            ])->save();
        }
    }

    /**
     * Carries a reviewer's edits from the structure that was read before onto the one just read. Keys can change when
     * the reading rules change, so an edit is followed by the NAME of the chapter, topic or concept it was made on; an
     * edit whose item no longer exists is dropped and counted, never guessed onto something else.
     *
     * @param array<string,mixed> $old old proposal
     * @param array<string,mixed> $oldEdits
     * @param array<string,mixed> $new new proposal
     * @return array{0:array{chapters:list<array<string,mixed>>},1:array<string,mixed>}
     */
    public function carryEdits(array $old, array $oldEdits, array $new): array
    {
        $norm = static fn ($s): string => TextbookNames::norm((string) $s);
        $newByName = [];
        foreach ((array) ($new['chapters'] ?? []) as $c) {
            $newByName[$norm($c['name'] ?? '')] ??= $c;
        }
        $oldByKey = [];
        foreach ((array) ($old['chapters'] ?? []) as $c) {
            $oldByKey[(string) $c['key']] = $c;
        }

        $out = [];
        $kept = $dropped = 0;
        foreach ((array) ($oldEdits['chapters'] ?? []) as $ce) {
            $oc = $oldByKey[(string) ($ce['key'] ?? '')] ?? null;
            $nc = $oc !== null ? ($newByName[$norm($oc['name'] ?? '')] ?? null) : null;
            if ($nc === null) {
                $dropped += 1 + count((array) ($ce['topics'] ?? []));
                continue;
            }
            // Old key -> name for topics, subtopics and concepts of this chapter.
            $oldName = [];
            foreach ((array) ($oc['topics'] ?? []) as $t) {
                $oldName[(string) $t['key']] = $t['name'] ?? '';
                foreach ((array) ($t['concepts'] ?? []) as $k) {
                    $oldName[(string) $k['key']] = $k['name'] ?? '';
                }
                foreach ((array) ($t['subtopics'] ?? []) as $s) {
                    $oldName[(string) $s['key']] = $s['name'] ?? '';
                    foreach ((array) ($s['concepts'] ?? []) as $k) {
                        $oldName[(string) $k['key']] = $k['name'] ?? '';
                    }
                }
            }
            // New name -> where it sits now.
            $topicAt = [];
            $conceptAt = [];
            foreach ((array) ($nc['topics'] ?? []) as $t) {
                $topicAt[$norm($t['name'] ?? '')] ??= ['topic' => $t['key'], 'sub' => null];
                foreach ((array) ($t['concepts'] ?? []) as $k) {
                    $conceptAt[$norm($k['name'] ?? '')] ??= ['topic' => $t['key'], 'sub' => null, 'key' => $k['key']];
                }
                foreach ((array) ($t['subtopics'] ?? []) as $s) {
                    $topicAt[$norm($s['name'] ?? '')] ??= ['topic' => $t['key'], 'sub' => $s['key']];
                    foreach ((array) ($s['concepts'] ?? []) as $k) {
                        $conceptAt[$norm($k['name'] ?? '')] ??= ['topic' => $t['key'], 'sub' => $s['key'], 'key' => $k['key']];
                    }
                }
            }
            $newKeyOfTopic = fn ($oldKey) => ($at = $topicAt[$norm($oldName[(string) $oldKey] ?? '')] ?? null) !== null ? ($at['sub'] ?? $at['topic']) : null;

            $tree = [];
            $place = function (array $at) use (&$tree): void {
                $tree[$at['topic']] ??= ['key' => $at['topic'], 'concepts' => [], 'subtopics' => []];
                if ($at['sub'] !== null) {
                    $tree[$at['topic']]['subtopics'][$at['sub']] ??= ['key' => $at['sub'], 'concepts' => []];
                }
            };
            $carryConcept = function (array $e) use ($norm, $oldName, $conceptAt, $newKeyOfTopic, $place, &$tree, &$kept, &$dropped): void {
                $at = $conceptAt[$norm($oldName[(string) ($e['key'] ?? '')] ?? '')] ?? null;
                if ($at === null) {
                    $dropped++;
                    return;
                }
                $e['key'] = $at['key'];
                if (isset($e['move_to_topic_key'])) {
                    $m = $newKeyOfTopic($e['move_to_topic_key']);
                    $m === null ? ($e['move_to_topic_key'] = null) : ($e['move_to_topic_key'] = $m);
                    if ($e['move_to_topic_key'] === null) {
                        unset($e['move_to_topic_key']);
                    }
                }
                if (isset($e['merge_into'])) {
                    $m = $conceptAt[$norm($oldName[(string) $e['merge_into']] ?? '')]['key'] ?? null;
                    $m === null ? ($e['merge_into'] = null) : ($e['merge_into'] = $m);
                    if ($e['merge_into'] === null) {
                        unset($e['merge_into']);
                    }
                }
                $place($at);
                if ($at['sub'] === null) {
                    $tree[$at['topic']]['concepts'][] = $e;
                } else {
                    $tree[$at['topic']]['subtopics'][$at['sub']]['concepts'][] = $e;
                }
                $kept++;
            };
            foreach ((array) ($ce['topics'] ?? []) as $te) {
                $at = $topicAt[$norm($oldName[(string) ($te['key'] ?? '')] ?? '')] ?? null;
                $attrs = array_intersect_key($te, array_flip(['name', 'included', 'approved']));
                if ($at !== null && $attrs !== []) {
                    $place($at);
                    if ($at['sub'] === null) {
                        $tree[$at['topic']] = $attrs + $tree[$at['topic']];
                    } else {
                        $tree[$at['topic']]['subtopics'][$at['sub']] = $attrs + $tree[$at['topic']]['subtopics'][$at['sub']];
                    }
                    $kept++;
                } elseif ($at === null && $attrs !== []) {
                    $dropped++;
                }
                foreach ((array) ($te['concepts'] ?? []) as $e) {
                    $carryConcept($e);
                }
                foreach ((array) ($te['subtopics'] ?? []) as $se) {
                    $sat = $topicAt[$norm($oldName[(string) ($se['key'] ?? '')] ?? '')] ?? null;
                    $sattrs = array_intersect_key($se, array_flip(['name', 'included', 'approved']));
                    if ($sat !== null && $sattrs !== []) {
                        $place($sat);
                        $tree[$sat['topic']]['subtopics'][$sat['sub'] ?? ''] = $sattrs + ($tree[$sat['topic']]['subtopics'][$sat['sub'] ?? ''] ?? []);
                        $kept++;
                    }
                    foreach ((array) ($se['concepts'] ?? []) as $e) {
                        $carryConcept($e);
                    }
                }
            }
            $chapter = ['key' => $nc['key'], 'topics' => []];
            foreach (['chapter_id', 'skip'] as $f) {
                if (array_key_exists($f, $ce)) {
                    $chapter[$f] = $ce[$f];
                    $kept++;
                }
            }
            foreach ($tree as $t) {
                $t['subtopics'] = array_values($t['subtopics']);
                $chapter['topics'][] = $t;
            }
            $out[] = $chapter;
        }

        $names = static function (array $p) use ($norm): array {
            $n = [];
            foreach ((array) ($p['chapters'] ?? []) as $c) {
                foreach ((array) ($c['topics'] ?? []) as $t) {
                    foreach (array_merge((array) ($t['concepts'] ?? []), ...array_map(fn ($s) => (array) ($s['concepts'] ?? []), (array) ($t['subtopics'] ?? []))) as $k) {
                        $n[$norm($c['name'] ?? '') . '|' . $norm($k['name'] ?? '')] = (string) ($k['name'] ?? '');
                    }
                }
            }

            return $n;
        };
        $before = $names($old);
        $after = $names($new);

        return [$this->sanitizeEdits(['chapters' => $out]), [
            'concepts_before' => count($before), 'concepts_after' => count($after),
            'added' => array_slice(array_values(array_diff_key($after, $before)), 0, 60),
            'removed' => array_slice(array_values(array_diff_key($before, $after)), 0, 60),
            'edits_carried' => $kept, 'edits_dropped' => $dropped,
        ]];
    }

    /** @return array<string,mixed> extracted counts, straight from the proposal */
    public function summaryOfProposal(array $proposal): array
    {
        $topics = $subtopics = $concepts = $flagged = 0;
        foreach ((array) ($proposal['chapters'] ?? []) as $c) {
            $flagged += count((array) ($c['flagged'] ?? []));
            foreach ((array) ($c['topics'] ?? []) as $t) {
                $topics++;
                $concepts += count((array) ($t['concepts'] ?? []));
                foreach ((array) ($t['subtopics'] ?? []) as $s) {
                    $subtopics++;
                    $concepts += count((array) ($s['concepts'] ?? []));
                }
            }
        }

        return [
            'chapters_detected' => count((array) ($proposal['chapters'] ?? [])),
            'topics' => $topics, 'subtopics' => $subtopics, 'concepts' => $concepts,
            'flagged_passages' => $flagged,
            'pages' => (int) ($proposal['document']['page_count'] ?? 0),
            'warnings' => array_slice(array_values((array) ($proposal['validation']['warnings'] ?? [])), 0, 20),
            'gaps' => array_slice(array_values((array) ($proposal['validation']['gaps'] ?? [])), 0, 20),
        ];
    }

    // ------------------------------------------------------------------ UI stage

    /** The label the Curriculum tab shows for a textbook, derived from extraction/storage state. */
    public static function uiStage(?DocumentPdfExtraction $rec, string $docStatus): string
    {
        if ($rec === null) {
            return $docStatus === 'failed' ? 'failed' : 'uploaded';
        }
        switch ($rec->textbook_status) {
            case 'stored':
                return 'fully_stored';
            case 'partially_stored':
                return 'partially_stored';
            case 'changes_pending':
                return 'changes_pending';
            case 'storing':
                return 'storing';
            case 'store_failed':
            case 'structure_failed':
                return 'failed';
            case 'awaiting_review':
                return 'ready_for_review';
            case 'structuring':
                return in_array($rec->textbook_stage, ['matching_chapters', 'extracting_topics', 'extracting_concepts'], true) ? $rec->textbook_stage : 'extracting_topics';
        }

        return match ($rec->status) {
            'queued' => 'queued',
            'processing' => str_contains((string) $rec->stage, 'ocr') ? 'running_ocr' : 'extracting_text',
            'completed', 'needs_review' => 'extracting_topics',
            default => 'failed',
        };
    }

    // ------------------------------------------------------------------ context

    /**
     * The textbook's extraction row, the optional curriculum it belongs to and the resolved target.
     *
     * @return array{rec:DocumentPdfExtraction,parent:?DocumentMaster,target:array<string,mixed>,parent_rec:?DocumentPdfExtraction}
     */
    public function context(DocumentMaster $textbook): array
    {
        $rec = DocumentPdfExtraction::where('document_id', $textbook->id)->where('pipeline', 'textbook')->orderByDesc('id')->first()
            ?? throw new TextbookStoreException('This document is not a textbook extraction.', [], 404);
        if ((int) ($rec->parent_document_id ?? 0) > 0) {
            $parent = DocumentMaster::where('id', (int) $rec->parent_document_id)->where('sub_institute_id', $textbook->sub_institute_id)->first()
                ?? throw new TextbookStoreException('The curriculum this textbook belongs to could not be found.', [], 404);
            $parentRec = DocumentPdfExtraction::where('document_id', $parent->id)->where('pipeline', 'curriculum')->orderByDesc('id')->first();
            $t = is_array($parentRec?->curriculum_summary) ? ($parentRec->curriculum_summary['target'] ?? null) : null;
            if (!$parentRec || $parentRec->curriculum_status !== 'stored' || !is_array($t) || empty($t['standard_id']) || empty($t['subject_id']) || empty($t['syear'])) {
                throw new TextbookStoreException('The curriculum has not been stored yet, so its chapters cannot be matched.');
            }
            $target = [
                'standard_id' => (int) $t['standard_id'], 'standard_name' => $t['standard_name'] ?? null,
                'subject_id' => (int) $t['subject_id'], 'subject_name' => $t['subject_name'] ?? null,
                'syear' => (int) $t['syear'], 'curriculum_id' => isset($t['curriculum_id']) ? (int) $t['curriculum_id'] : null,
            ];

            return ['rec' => $rec, 'parent' => $parent, 'target' => $target, 'parent_rec' => $parentRec];
        }

        $tenant = (int) $textbook->sub_institute_id;
        $t = is_array($rec->textbook_summary) && is_array($rec->textbook_summary['target'] ?? null)
            ? $rec->textbook_summary['target']
            : [];
        $standardId = !empty($t['standard_id']) ? (int) $t['standard_id'] : null;
        $subjectId = !empty($t['subject_id']) ? (int) $t['subject_id'] : null;
        $syear = !empty($t['syear']) ? (int) $t['syear'] : $this->defaultSyear($tenant, $textbook->academic_year, $standardId, $subjectId);

        $standardName = $t['standard_name'] ?? null;
        if ($standardId !== null && ($standardName === null || $standardName === '')) {
            $standardName = DB::table('standard')->where('sub_institute_id', $tenant)->where('id', $standardId)->value('name');
        }
        $subjectName = $t['subject_name'] ?? null;
        if ($subjectId !== null && ($subjectName === null || $subjectName === '')) {
            $subRow = DB::table('sub_std_map as m')->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', $standardId)->where('s.id', $subjectId)->first(['s.subject_name', 'm.display_name']);
            $subjectName = $subRow ? trim((string) ($subRow->display_name ?: $subRow->subject_name)) : DB::table('subject')->where('id', $subjectId)->value('subject_name');
        }

        $target = [
            'standard_id' => $standardId,
            'standard_name' => $standardName !== null ? trim((string) $standardName) : null,
            'subject_id' => $subjectId,
            'subject_name' => $subjectName !== null ? trim((string) $subjectName) : null,
            'syear' => $syear,
            'curriculum_id' => null,
        ];

        return ['rec' => $rec, 'parent' => null, 'target' => $target, 'parent_rec' => null];
    }

    /** @return list<array<string,mixed>>|array<string,mixed> */
    public function targetCandidates(int $tenant, ?int $standardId = null, ?int $subjectId = null): array
    {
        $standards = DB::table('standard')
            ->where('sub_institute_id', $tenant)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->name)])
            ->all();

        $subjects = [];
        if ($standardId !== null && $standardId > 0) {
            $subjects = DB::table('sub_std_map as m')
                ->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', $standardId)
                ->where('m.status', 1)->whereNull('m.deleted_at')
                ->where('s.sub_institute_id', $tenant)
                ->select('s.id', 's.subject_name', 'm.display_name')
                ->distinct()->orderBy('s.subject_name')->get()
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) ($r->display_name ?: $r->subject_name))])
                ->all();
        }

        $chapters = [];
        if ($standardId !== null && $standardId > 0 && $subjectId !== null && $subjectId > 0) {
            $cq = DB::table('chapter_master')
                ->where('sub_institute_id', $tenant)
                ->where('standard_id', $standardId)
                ->where('subject_id', $subjectId);
            if (TextbookChapterOrigin::supported()) {
                $cq->where(fn ($w) => $w->whereNull('source_type')->orWhere('source_type', '!=', TextbookChapterOrigin::TYPE));
            }
            $chapters = $cq->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'chapter_name'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'name' => trim((string) $r->chapter_name)])
                ->all();
        }

        $curriculums = [];
        if (app(\App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService::class)->hasPipelineColumns()) {
            $rows = DocumentPdfExtraction::where('sub_institute_id', $tenant)
                ->where('pipeline', 'curriculum')->where('curriculum_status', 'stored')
                ->orderByDesc('id')->get(['document_id', 'curriculum_summary'])->unique('document_id');
            if ($rows->isNotEmpty()) {
                $docs = DocumentMaster::whereIn('id', $rows->pluck('document_id'))->whereNull('deleted_at')->get(['id', 'title'])->keyBy('id');
                foreach ($rows as $row) {
                    $doc = $docs[$row->document_id] ?? null;
                    $t = is_array($row->curriculum_summary) ? ($row->curriculum_summary['target'] ?? []) : [];
                    if (!$doc || empty($t['standard_id']) || empty($t['subject_id'])) {
                        continue;
                    }
                    $curriculums[] = [
                        'id' => (int) $doc->id,
                        'title' => (string) $doc->title,
                        'standard_id' => (int) $t['standard_id'],
                        'standard_name' => $t['standard_name'] ?? null,
                        'subject_id' => (int) $t['subject_id'],
                        'subject_name' => $t['subject_name'] ?? null,
                        'syear' => isset($t['syear']) ? (int) $t['syear'] : null,
                    ];
                }
            }
        }

        return [
            'standards' => $standards,
            'subjects' => $subjects,
            'chapters' => $chapters,
            'syear' => $this->defaultSyear($tenant, null, $standardId, $subjectId),
            'curriculums' => $curriculums,
        ];
    }

    /** Updates standard, subject and year on a standalone textbook and returns the refreshed review. */
    public function updateTarget(DocumentMaster $textbook, DocumentStorageService $storage, array $input, ?int $userId): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        if ((int) ($rec->parent_document_id ?? 0) > 0) {
            throw new TextbookStoreException('This textbook inherits standard, subject and year from its curriculum.', [], 409);
        }
        $tenant = (int) $textbook->sub_institute_id;
        $standardId = !empty($input['standard_id']) ? (int) $input['standard_id'] : null;
        $subjectId = !empty($input['subject_id']) ? (int) $input['subject_id'] : null;
        $syear = !empty($input['syear']) ? (int) $input['syear'] : $this->defaultSyear($tenant, $textbook->academic_year, $standardId, $subjectId);

        $standard = $standardId !== null
            ? DB::table('standard')->where('sub_institute_id', $tenant)->where('id', $standardId)->first(['id', 'name'])
            : null;
        if ($standardId !== null && !$standard) {
            throw new TextbookStoreException('The chosen standard does not belong to this school.', ['target' => ['Select a valid standard.']], 422);
        }
        $subject = null;
        if ($subjectId !== null) {
            if ($standard === null) {
                throw new TextbookStoreException('Choose a standard before selecting a subject.', ['target' => ['Select a standard first.']], 422);
            }
            $subject = DB::table('sub_std_map as m')
                ->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', $standard->id)
                ->where('m.status', 1)->whereNull('m.deleted_at')
                ->where('s.sub_institute_id', $tenant)->where('s.id', $subjectId)
                ->first(['s.id', 's.subject_name', 'm.display_name']);
            if (!$subject) {
                throw new TextbookStoreException('The chosen subject is not mapped to this standard.', ['target' => ['Select a valid subject for this standard.']], 422);
            }
        }

        $summary = is_array($rec->textbook_summary) ? $rec->textbook_summary : [];
        $summary['target'] = [
            'standard_id' => $standard ? (int) $standard->id : null,
            'standard_name' => $standard ? trim((string) $standard->name) : null,
            'subject_id' => $subject ? (int) $subject->id : null,
            'subject_name' => $subject ? trim((string) ($subject->display_name ?: $subject->subject_name)) : null,
            'syear' => $syear,
        ];
        $rec->forceFill(['textbook_summary' => $summary])->save();
        DocumentAuditService::log($textbook, 'textbook_target_updated', $userId, $summary['target']);

        return $this->review($textbook, $storage);
    }

    private function defaultSyear(int $tenant, ?string $docYear, ?int $standardId = null, ?int $subjectId = null): ?int
    {
        if (is_string($docYear) && preg_match('/\b(20\d{2})\b/', $docYear, $m) === 1) {
            return (int) $m[1];
        }
        if ($standardId !== null && $subjectId !== null && Schema::hasTable('chapter_master') && Schema::hasColumn('chapter_master', 'syear')) {
            $cy = DB::table('chapter_master')
                ->where('sub_institute_id', $tenant)
                ->where('standard_id', $standardId)
                ->where('subject_id', $subjectId)
                ->max('syear');
            if ($cy !== null && (int) $cy > 0) {
                return (int) $cy;
            }
        }
        foreach (['academic_year' => 'syear', 'chapter_master' => 'syear', 'school_setup' => 'syear'] as $table => $col) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $col)) {
                $q = DB::table($table);
                if (Schema::hasColumn($table, 'sub_institute_id')) {
                    $q->where('sub_institute_id', $tenant);
                }
                $y = $q->max($col);
                if ($y !== null && (int) $y > 0) {
                    return (int) $y;
                }
            }
        }

        return (int) date('Y');
    }

    /** Best-effort unambiguous hint match for standalone textbooks uploaded without target fields. */
    private function inferTargetFromDocument(DocumentMaster $doc, array $proposal): array
    {
        $tenant = (int) $doc->sub_institute_id;
        $text = trim(($doc->title ?? '') . ' ' . ($doc->original_file_name ?? '') . ' ' . ($proposal['document']['title'] ?? '') . ' ' . ($doc->subject ?? ''));
        $syear = $this->defaultSyear($tenant, $doc->academic_year);

        $stdId = null;
        $stdName = null;
        if (preg_match('/\b(?:class|std|standard|grade)\s*[-–:]?\s*(\d{1,2})\b/i', $text, $m) === 1) {
            $num = (int) $m[1];
            $matches = [];
            foreach (DB::table('standard')->where('sub_institute_id', $tenant)->get(['id', 'name']) as $s) {
                if (preg_match('/\b' . $num . '\b/', (string) $s->name) === 1) {
                    $matches[] = $s;
                }
            }
            if (count($matches) === 1) {
                $stdId = (int) $matches[0]->id;
                $stdName = trim((string) $matches[0]->name);
            }
        }

        $subId = null;
        $subName = null;
        if ($stdId !== null) {
            $lowerText = mb_strtolower($text);
            $matchedSubs = [];
            $rows = DB::table('sub_std_map as m')->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', $stdId)->where('m.status', 1)->whereNull('m.deleted_at')
                ->where('s.sub_institute_id', $tenant)
                ->get(['s.id', 's.subject_name', 'm.display_name']);
            foreach ($rows as $r) {
                $candidates = array_filter([mb_strtolower(trim((string) $r->subject_name)), mb_strtolower(trim((string) $r->display_name))]);
                foreach ($candidates as $name) {
                    if ($name !== '' && mb_strlen($name) >= 4 && str_contains($lowerText, $name)) {
                        $matchedSubs[(int) $r->id] = $r;
                        break;
                    }
                }
            }
            if (count($matchedSubs) === 1) {
                $sub = reset($matchedSubs);
                $subId = (int) $sub->id;
                $subName = trim((string) ($sub->display_name ?: $sub->subject_name));
            }
        }

        return array_filter([
            'standard_id' => $stdId,
            'standard_name' => $stdName,
            'subject_id' => $subId,
            'subject_name' => $subName,
            'syear' => $syear,
        ], static fn ($v) => $v !== null);
    }

    /** Recovers standard, subject and year from an already-linked single chapter or stored textbook topics. */
    private function inferTargetFromStoredChapters(DocumentMaster $doc, ?int $singleChapterId = null): array
    {
        if (!Schema::hasTable('chapter_master')) {
            return [];
        }
        $chapterIds = $singleChapterId !== null && $singleChapterId > 0 ? [$singleChapterId] : [];
        foreach ($this->actualStoredByChapter($doc) as $ch) {
            if (!empty($ch['chapter_id'])) {
                $chapterIds[] = (int) $ch['chapter_id'];
            }
        }
        $chapterIds = array_values(array_unique(array_filter($chapterIds, static fn ($id) => $id > 0)));
        if ($chapterIds === []) {
            return [];
        }
        $chRow = DB::table('chapter_master')
            ->where('sub_institute_id', (int) $doc->sub_institute_id)
            ->whereIn('id', $chapterIds)
            ->whereNotNull('standard_id')
            ->whereNotNull('subject_id')
            ->orderByDesc('id')
            ->first(['standard_id', 'subject_id', 'syear']);
        if (!$chRow) {
            return [];
        }
        $stdId = (int) $chRow->standard_id;
        $subId = (int) $chRow->subject_id;
        $stdName = (string) (DB::table('standard')->where('sub_institute_id', (int) $doc->sub_institute_id)->where('id', $stdId)->value('name') ?? '');
        $subRow = DB::table('sub_std_map as m')
            ->join('subject as s', 's.id', '=', 'm.subject_id')
            ->where('m.standard_id', $stdId)->where('m.status', 1)->whereNull('m.deleted_at')
            ->where('s.sub_institute_id', (int) $doc->sub_institute_id)->where('s.id', $subId)
            ->first(['s.subject_name', 'm.display_name']);
        $subName = $subRow ? trim((string) ($subRow->display_name ?: $subRow->subject_name)) : '';

        return array_filter([
            'standard_id' => $stdId > 0 ? $stdId : null,
            'standard_name' => $stdName !== '' ? trim($stdName) : null,
            'subject_id' => $subId > 0 ? $subId : null,
            'subject_name' => $subName !== '' ? $subName : null,
            'syear' => !empty($chRow->syear) ? (int) $chRow->syear : null,
        ], static fn ($v) => $v !== null);
    }

    /** @param array<string,mixed> $target */
    private function assertTargetReady(array $target): void
    {
        if (empty($target['standard_id']) || empty($target['subject_id']) || empty($target['syear'])) {
            throw new TextbookStoreException(
                'Choose the standard, subject and academic year before storing this textbook.',
                ['target' => ['Select a standard, subject and academic year before storing.']],
                422
            );
        }
    }

    /** @return list<array{id:int,name:string,sort_order:?int,has_topics:bool}> */
    public function chapterOptions(DocumentMaster $textbook, array $target, ?DocumentPdfExtraction $parentRec = null): array
    {
        if (empty($target['standard_id']) || empty($target['subject_id'])) {
            return [];
        }
        $ids = $parentRec !== null
            ? array_values(array_filter(array_map(fn ($i) => (int) ($i['chapter_id'] ?? 0), (array) ($parentRec->curriculum_summary['chapter_ids'] ?? []))))
            : [];
        $q = DB::table('chapter_master')->where('sub_institute_id', $textbook->sub_institute_id)
            ->where('standard_id', $target['standard_id'])->where('subject_id', $target['subject_id']);
        if (TextbookChapterOrigin::supported()) {
            // A chapter a textbook created for itself is not a curriculum chapter and is never offered as one.
            $q->where(fn ($w) => $w->whereNull('source_type')->orWhere('source_type', '!=', TextbookChapterOrigin::TYPE));
        }
        if ($ids !== []) {
            $q->whereIn('id', $ids);
        }
        $rows = $q->orderBy('sort_order')->orderBy('id')->get(['id', 'chapter_name', 'sort_order']);
        $withTopics = DB::table('topic_master')->whereIn('chapter_id', $rows->pluck('id'))->distinct()->pluck('chapter_id')->flip();
        // What the curriculum itself says about each chapter (outcome and competency statements): evidence for ranking suggestions.
        $vocab = [];
        $count = [];
        if (!empty($target['curriculum_id']) && Schema::hasTable('lms_learning_outcomes')) {
            foreach (DB::table('lms_learning_outcomes')->where('curriculum_id', (int) $target['curriculum_id'])->whereIn('chapter_id', $rows->pluck('id'))->get(['chapter_id', 'description']) as $o) {
                $vocab[(int) $o->chapter_id] = ($vocab[(int) $o->chapter_id] ?? '') . ' ' . $o->description;
                $count[(int) $o->chapter_id] = ($count[(int) $o->chapter_id] ?? 0) + 1;
            }
        }

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'name' => (string) $r->chapter_name,
            'sort_order' => $r->sort_order !== null ? (int) $r->sort_order : null, 'has_topics' => isset($withTopics[$r->id]),
            'vocab' => trim($vocab[(int) $r->id] ?? ''), 'outcome_count' => $count[(int) $r->id] ?? 0,
        ])->all();
    }

    /** Curriculum chapter choices for the upload dialog; identity and scope are derived from the stored curriculum. */
    public function curriculumChapterOptions(DocumentMaster $curriculum): array
    {
        $rec = DocumentPdfExtraction::where('document_id', $curriculum->id)->where('pipeline', 'curriculum')->orderByDesc('id')->first();
        if (!$rec || $rec->curriculum_status !== 'stored' || !is_array($rec->curriculum_summary['target'] ?? null)) {
            return [];
        }
        $target = $rec->curriculum_summary['target'];
        return array_map(static fn ($row) => ['id' => $row['id'], 'name' => $row['name']], $this->chapterOptions(
            $curriculum,
            ['standard_id' => (int) $target['standard_id'], 'subject_id' => (int) $target['subject_id'], 'curriculum_id' => isset($target['curriculum_id']) ? (int) $target['curriculum_id'] : null],
            $rec
        ));
    }

    // ------------------------------------------------------------------ proposal and edits

    /** @return array<string,mixed> */
    public function loadProposal(DocumentPdfExtraction $rec, DocumentStorageService $storage): array
    {
        if (!$rec->structure_storage_path) {
            throw new TextbookStoreException('This textbook has no topics and concepts yet.', [], 409);
        }
        $raw = $storage->get($rec->structure_storage_path);
        if ($rec->structure_sha256 && !hash_equals($rec->structure_sha256, hash('sha256', $raw))) {
            throw new TextbookStoreException('The saved textbook structure no longer matches its checksum; extract the textbook again.', [], 409);
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    public function loadEdits(DocumentPdfExtraction $rec, DocumentStorageService $storage): array
    {
        if (!$rec->review_storage_path) {
            return [];
        }
        $raw = $storage->get($rec->review_storage_path);
        if ($rec->review_sha256 && !hash_equals($rec->review_sha256, hash('sha256', $raw))) {
            return [];
        }

        return json_decode($raw, true) ?: [];
    }

    /**
     * Keeps only the fields a reviewer may change. Evidence, pages, keys and counts are never taken from the client.
     *
     * @param array<string,mixed> $in
     * @return array{chapters:list<array<string,mixed>>}
     */
    public function sanitizeEdits(array $in): array
    {
        $str = fn ($v, int $max) => is_string($v) ? mb_substr(trim($v), 0, $max) : null;
        $key = fn ($v) => is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) ? $v : null;
        $keyList = function ($v) use ($key): ?array {
            if (!is_array($v)) {
                return null;
            }
            $out = [];
            foreach (array_slice($v, 0, 2000) as $item) {
                $k = $key($item);
                if ($k !== null && !in_array($k, $out, true)) {
                    $out[] = $k;
                }
            }

            return $out;
        };
        $concept = function (array $c) use ($str, $key): ?array {
            $k = $key($c['key'] ?? null);
            if ($k === null) {
                return null;
            }
            $o = ['key' => $k];
            if (isset($c['name'])) {
                $o['name'] = $str($c['name'], self::MAX_CONCEPT_NAME);
            }
            foreach (['description', 'definition'] as $f) {
                if (array_key_exists($f, $c)) {
                    $o[$f] = $c[$f] === null ? null : $str($c[$f], self::MAX_TEXT);
                }
            }
            foreach (['included', 'approved'] as $f) {
                if (isset($c[$f])) {
                    $o[$f] = (bool) $c[$f];
                }
            }
            foreach (['move_to_topic_key', 'merge_into'] as $f) {
                if (!empty($c[$f]) && $key($c[$f]) !== null) {
                    $o[$f] = $c[$f];
                }
            }
            if (isset($c['intelligence']) && is_array($c['intelligence'])) {
                $d = $this->sanitizeIntelligenceEdits($c['intelligence']);
                if ($d !== []) {
                    $o['intelligence'] = $d;
                }
            }

            return $o;
        };
        $topic = function (array $t) use ($str, $key, $keyList, $concept): ?array {
            $k = $key($t['key'] ?? null);
            if ($k === null) {
                return null;
            }
            $o = ['key' => $k];
            if (isset($t['name'])) {
                $o['name'] = $str($t['name'], self::MAX_NAME);
            }
            foreach (['included', 'approved'] as $f) {
                if (isset($t[$f])) {
                    $o[$f] = (bool) $t[$f];
                }
            }
            if (!empty($t['merge_into']) && $key($t['merge_into']) !== null) {
                $o['merge_into'] = $t['merge_into'];
            }
            if (($co = $keyList($t['concept_order'] ?? null)) !== null) {
                $o['concept_order'] = $co;
            }
            if (($so = $keyList($t['subtopic_order'] ?? null)) !== null) {
                $o['subtopic_order'] = $so;
            }
            $o['concepts'] = array_values(array_filter(array_map(fn ($c) => is_array($c) ? $concept($c) : null, (array) ($t['concepts'] ?? []))));

            return $o;
        };

        $chapters = [];
        foreach (array_slice((array) ($in['chapters'] ?? []), 0, 500) as $c) {
            $k = $key($c['key'] ?? null);
            if ($k === null || !is_array($c)) {
                continue;
            }
            $o = ['key' => $k];
            if (array_key_exists('chapter_id', $c)) {
                $o['chapter_id'] = $c['chapter_id'] === null ? null : (int) $c['chapter_id'];
            }
            if (isset($c['skip'])) {
                $o['skip'] = (bool) $c['skip'];
            }
            if (($to = $keyList($c['topic_order'] ?? null)) !== null) {
                $o['topic_order'] = $to;
            }
            $o['topics'] = [];
            foreach (array_slice((array) ($c['topics'] ?? []), 0, 2000) as $t) {
                if (!is_array($t) || ($to = $topic($t)) === null) {
                    continue;
                }
                $to['subtopics'] = [];
                foreach ((array) ($t['subtopics'] ?? []) as $s) {
                    if (is_array($s) && ($so = $topic($s)) !== null) {
                        $to['subtopics'][] = $so;
                    }
                }
                $o['topics'][] = $to;
            }
            $chapters[] = $o;
        }

        return ['chapters' => $chapters];
    }

    // ------------------------------------------------------------------ review

    /**
     * A teacher's decisions on Concept Intelligence items: section => item ref => {decision: approve|reject|reset|add, fields: reworded text}.
     * Only known sections, valid refs (12-char hex or manual_*) and editable text fields are kept.
     *
     * @param array<string,mixed> $in
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function sanitizeIntelligenceEdits(array $in): array
    {
        $out = [];
        $n = 0;
        foreach ($in as $section => $items) {
            if (!is_string($section) || !array_key_exists($section, TextbookConceptIntelligence::SECTIONS) || !is_array($items)) {
                continue;
            }
            foreach ($items as $ref => $d) {
                $ref = (string) $ref; // an all-digit ref is an integer array key
                if (preg_match('/^(?:[a-f0-9]{12}|manual(?:_[A-Za-z0-9_-]{1,32})?)$/', $ref) !== 1 || !is_array($d) || ++$n > 400) {
                    continue;
                }
                $e = [];
                if (in_array($d['decision'] ?? null, ['approve', 'reject', 'reset', 'add'], true)) {
                    $e['decision'] = $d['decision'];
                }
                $fields = [];
                foreach ((array) ($d['fields'] ?? []) as $f => $v) {
                    if (in_array($f, TextbookConceptIntelligence::EDITABLE, true) && (is_string($v) || is_int($v) || is_float($v))) {
                        $trimmed = trim((string) $v);
                        if ($trimmed !== '') {
                            $fields[$f] = mb_substr($trimmed, 0, 1500);
                        }
                    }
                }
                if ($fields !== []) {
                    $e['fields'] = $fields;
                }
                if ($e !== []) {
                    $out[$section][$ref] = $e;
                }
            }
        }

        return $out;
    }

    /**
     * The client sends only what changed since it loaded the review, and that review already includes earlier saves, so a
     * save replaces nothing: it is laid over the saved edits (chapters, topics, subtopics and concepts matched by key).
     *
     * @param array<string,mixed> $old
     * @param array<string,mixed> $new
     * @return array<string,mixed>
     */
    public function mergeEdits(array $old, array $new): array
    {
        $byKey = function (array $oldList, array $newList, callable $merge): array {
            $map = [];
            foreach ($oldList as $o) {
                $map[(string) $o['key']] = $o;
            }
            foreach ($newList as $n) {
                $k = (string) $n['key'];
                $map[$k] = isset($map[$k]) ? $merge($map[$k], $n) : $n;
            }

            return array_values($map);
        };
        $concept = function (array $o, array $n): array {
            $m = array_merge($o, $n);
            if (isset($o['intelligence']) || isset($n['intelligence'])) {
                $i = (array) ($o['intelligence'] ?? []);
                foreach ((array) ($n['intelligence'] ?? []) as $sec => $refs) {
                    foreach ($refs as $ref => $d) {
                        $i[$sec][$ref] = array_merge((array) ($i[$sec][$ref] ?? []), $d, isset($d['fields']) ? ['fields' => array_merge((array) ($i[$sec][$ref]['fields'] ?? []), $d['fields'])] : []);
                    }
                }
                $m['intelligence'] = $i;
            }

            return $m;
        };
        $topic = null;
        $topic = function (array $o, array $n) use (&$topic, $byKey, $concept): array {
            $m = array_merge($o, array_diff_key($n, ['concepts' => 1, 'subtopics' => 1]));
            $m['concepts'] = $byKey((array) ($o['concepts'] ?? []), (array) ($n['concepts'] ?? []), $concept);
            $m['subtopics'] = $byKey((array) ($o['subtopics'] ?? []), (array) ($n['subtopics'] ?? []), $topic);

            return $m;
        };
        $chapter = function (array $o, array $n) use ($byKey, $topic): array {
            $m = array_merge($o, array_diff_key($n, ['topics' => 1]));
            $m['topics'] = $byKey((array) ($o['topics'] ?? []), (array) ($n['topics'] ?? []), $topic);

            return $m;
        };

        return ['chapters' => $byKey((array) ($old['chapters'] ?? []), (array) ($new['chapters'] ?? []), $chapter)];
    }

    /**
     * @param array<string,mixed> $edits sanitised edits
     * @return array<string,mixed> only each concept's intelligence decisions
     */
    public function intelligenceOnly(array $edits): array
    {
        $concepts = static function (array $list): array {
            $out = [];
            foreach ($list as $c) {
                if (!empty($c['intelligence'])) {
                    $out[] = ['key' => $c['key'], 'intelligence' => $c['intelligence']];
                }
            }

            return $out;
        };
        $topics = null;
        $topics = function (array $list) use (&$topics, $concepts): array {
            $out = [];
            foreach ($list as $t) {
                $o = ['key' => $t['key'], 'concepts' => $concepts((array) ($t['concepts'] ?? [])), 'subtopics' => $topics((array) ($t['subtopics'] ?? []))];
                if ($o['concepts'] !== [] || $o['subtopics'] !== []) {
                    $out[] = $o;
                }
            }

            return $out;
        };
        $chapters = [];
        foreach ((array) ($edits['chapters'] ?? []) as $c) {
            $t = $topics((array) ($c['topics'] ?? []));
            if ($t !== []) {
                $chapters[] = ['key' => $c['key'], 'topics' => $t];
            }
        }

        return ['chapters' => $chapters];
    }

    /** @param list<array<string,mixed>> $chapters */
    private function assertSingleChapterScope(DocumentPdfExtraction $rec, array $chapters): void
    {
        $selected = (int) ($rec->single_chapter_id ?? 0);
        if ($selected <= 0 || (int) ($rec->parent_document_id ?? 0) === 0) {
            // Standalone single-chapter uploads pre-select the uploaded chapter while allowing manual chapter reassignment if needed.
            return;
        }
        foreach ($chapters as $chapter) {
            if (!empty($chapter['skip'])) continue;
            if ((int) ($chapter['mapping']['chapter_id'] ?? 0) !== $selected) {
                throw new TextbookStoreException('This PDF is restricted to its selected curriculum chapter.', [(string) $chapter['key'] => ['The mapped chapter must remain the one selected at upload.']], 422);
            }
        }
    }

    /** @param list<array<string,mixed>> $chapters */
    private function assertConceptIntelligence(array $chapters): void
    {
        $expected = array_keys(TextbookConceptIntelligence::SECTIONS);
        foreach ($chapters as $chapter) {
            foreach ((array) ($chapter['topics'] ?? []) as $topic) {
                foreach (array_merge((array) ($topic['concepts'] ?? []), ...array_map(static fn ($sub) => (array) ($sub['concepts'] ?? []), (array) ($topic['subtopics'] ?? []))) as $concept) {
                    $sections = (array) ($concept['intelligence']['sections'] ?? []);
                    if (array_keys($sections) !== $expected) {
                        throw new TextbookStoreException('Concept Intelligence is incomplete.', [(string) ($chapter['key'] ?? '') => ['Every concept must contain all 18 sections before approval.']], 422);
                    }
                    foreach ($sections as $key => $section) {
                        if ((int) ($section['count'] ?? -1) !== count((array) ($section['items'] ?? []))
                            || ((int) ($section['count'] ?? 0) === 0 && trim((string) ($section['reason'] ?? '')) === '')) {
                            throw new TextbookStoreException('Concept Intelligence validation failed.', [(string) ($concept['key'] ?? '') => ['Section "' . $key . '" has empty or invalid content.']], 422);
                        }
                        foreach ((array) ($section['items'] ?? []) as $item) {
                            if (!is_array($item) || count(array_filter($item, static fn ($value) => is_string($value) ? trim($value) !== '' : $value !== null && $value !== [])) === 0) {
                                throw new TextbookStoreException('Concept Intelligence validation failed.', [(string) ($concept['key'] ?? '') => ['Section "' . $key . '" contains empty content.']], 422);
                            }
                        }
                    }
                }
            }
        }
    }

    /** @return array<string,mixed> TextbookReview */
    public function review(DocumentMaster $textbook, DocumentStorageService $storage, ?array $editsOverride = null): array
    {
        ['rec' => $rec, 'parent' => $parent, 'target' => $target, 'parent_rec' => $parentRec] = $this->context($textbook);
        $proposal = $this->loadProposal($rec, $storage);
        $edits = $editsOverride ?? $this->loadEdits($rec, $storage);
        $options = $this->chapterOptions($textbook, $target, $parentRec);
        if ((int) ($rec->single_chapter_id ?? 0) > 0 && (int) ($rec->parent_document_id ?? 0) > 0) {
            // A curriculum-bound single-chapter upload is scoped to its selected curriculum chapter.
            $options = array_values(array_filter($options, fn ($option) => (int) $option['id'] === (int) $rec->single_chapter_id));
        }
        $own = TextbookChapterOrigin::forDocument((int) $textbook->sub_institute_id, (int) $textbook->id);
        $existing = $this->existingIndex(array_merge(array_column($options, 'id'), array_column($own, 'id')));
        $stored = $this->storedCounts($rec);
        $actualStored = $this->actualStoredByChapter($textbook);
        $a = $this->assembler->assemble($proposal, $edits, $options, $existing, $stored, $own, $actualStored);
        $a['chapters'] = $this->intelligence->attach($a['chapters'], $target);
        $this->attachIntelligencePendingUpdates($a);
        $this->attachDatabaseCounts($a);
        $computedStatus = $this->computeTextbookStatus($a);
        $stage = in_array($rec->textbook_status, ['structuring', 'storing', 'store_failed', 'structure_failed'], true)
            ? self::uiStage($rec, (string) $textbook->processing_status)
            : self::uiStageFromStatus($computedStatus);

        $standalone = $parent === null;
        $candidates = $standalone
            ? $this->targetCandidates((int) $textbook->sub_institute_id, $target['standard_id'])
            : ['standards' => [], 'subjects' => []];

        return [
            'textbook' => ['id' => (int) $textbook->id, 'title' => (string) $textbook->title, 'total_pages' => (int) ($proposal['document']['page_count'] ?? $rec->total_pages ?? 0)],
            'standalone' => $standalone,
            'target' => [
                'curriculum_id' => $target['curriculum_id'], 'standard_id' => $target['standard_id'], 'standard_name' => $target['standard_name'],
                'subject_id' => $target['subject_id'], 'subject_name' => $target['subject_name'], 'syear' => $target['syear'],
                'standard_candidates' => $candidates['standards'],
                'subject_candidates' => $candidates['subjects'],
            ],
            // Concept Intelligence preview per concept (18 sections with status), computed offline from the saved text.
            'chapters' => $a['chapters'],
            'chapter_options' => $options,
            'rebuild' => is_array($rec->textbook_summary) ? ($rec->textbook_summary['rebuild'] ?? null) : null,
            'totals' => $a['totals'],
            'textbook_status' => $computedStatus,
            'stage' => $stage,
            'read_only' => false,
        ];
    }

    /** @return array<string,mixed> */
    public function saveEdits(DocumentMaster $textbook, DocumentStorageService $storage, array $input, ?int $userId): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        if (!in_array($rec->textbook_status, ['awaiting_review', 'partially_stored', 'changes_pending', 'stored', 'store_failed'], true)) {
            throw new TextbookStoreException('This textbook is not ready for review yet.', [], 409);
        }
        $clean = $this->sanitizeEdits($input);
        if ((int) ($rec->single_chapter_id ?? 0) > 0 && (int) ($rec->parent_document_id ?? 0) > 0) {
            foreach ((array) ($clean['chapters'] ?? []) as $edit) {
                if (array_key_exists('chapter_id', $edit) && (int) $edit['chapter_id'] !== (int) $rec->single_chapter_id) {
                    throw new TextbookStoreException('A single-chapter PDF cannot be remapped to another chapter.', [(string) ($edit['key'] ?? '') => ['The upload is locked to its selected curriculum chapter.']], 422);
                }
            }
        }
        $edits = $this->mergeEdits($this->loadEdits($rec, $storage), $clean);
        $this->writeEdits($textbook, $rec, $storage, $edits);
        $review = $this->review($textbook, $storage, $edits);
        $this->refreshSummary($rec, $review['totals'], $review['textbook_status']);
        DocumentAuditService::log($textbook, 'textbook_review_saved', $userId, ['chapters' => count($edits['chapters'])]);

        return $review;
    }

    /**
     * Completes the mapping of a chapter that was stored before it had a curriculum chapter: its topics, concepts and
     * everything else filed under the textbook's own chapter row move to the chosen curriculum chapter, and the own row is
     * removed. Nothing is merged silently: a name that already exists in the curriculum chapter, or a chapter that already
     * has Concept Intelligence of its own, stops the move so no content is overwritten or duplicated.
     *
     * @return array<string,mixed> TextbookReview
     */
    public function mapStoredChapter(DocumentMaster $textbook, DocumentStorageService $storage, string $chapterKey, int $curriculumChapterId, ?int $userId): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        $tenant = (int) $textbook->sub_institute_id;
        $own = TextbookChapterOrigin::forDocument($tenant, (int) $textbook->id)[$chapterKey] ?? null;
        if ((int) ($rec->single_chapter_id ?? 0) > 0) {
            throw new TextbookStoreException('This chapter PDF is already mapped to its selected curriculum chapter.', [], 409);
        }
        if ($own === null) {
            throw new TextbookStoreException('This chapter has not been stored under its own textbook chapter, so there is nothing to move. Choose the curriculum chapter in the review instead.', [], 409);
        }
        $options = $this->chapterOptions($textbook, $ctx['target'], $ctx['parent_rec']);
        if (!in_array($curriculumChapterId, array_column($options, 'id'), true)) {
            throw new TextbookStoreException('That is not a curriculum chapter of this standard and subject.', [$chapterKey => ['Choose one of the curriculum chapters offered.']], 422);
        }
        $norm = static fn (string $s): string => TextbookNames::norm($s);
        $clash = [];
        foreach (['topic_master' => 'topic', 'lms_concept' => 'concept'] as $table => $what) {
            $mine = DB::table($table)->where('chapter_id', $own['id'])->pluck('name')->map($norm)->filter()->all();
            foreach (DB::table($table)->where('chapter_id', $curriculumChapterId)->pluck('name') as $n) {
                if (in_array($norm((string) $n), $mine, true)) {
                    $clash[] = ucfirst($what) . ' "' . $n . '" already exists in that curriculum chapter.';
                }
            }
        }
        if (Schema::hasTable('semantic_intelligence')
            && DB::table('semantic_intelligence')->where('chapter_id', $own['id'])->exists()
            && DB::table('semantic_intelligence')->where('chapter_id', $curriculumChapterId)->exists()) {
            $clash[] = 'That curriculum chapter already has Concept Intelligence of its own, which cannot be merged automatically.';
        }
        if ($clash !== []) {
            throw new TextbookStoreException('The chapter cannot be moved without duplicating or overwriting content.', [$chapterKey => array_slice($clash, 0, 10)], 409);
        }

        DB::transaction(function () use ($own, $curriculumChapterId, $tenant): void {
            foreach ($this->tablesWithChapter() as $table) {
                DB::table($table)->where('chapter_id', $own['id'])->update(['chapter_id' => $curriculumChapterId]);
            }
            DB::table('chapter_master')->where('id', $own['id'])->where('sub_institute_id', $tenant)->where('source_type', TextbookChapterOrigin::TYPE)->delete();
        });
        \App\Support\ChapterMasterCache::bump($tenant, (int) $ctx['target']['standard_id'], (int) $ctx['target']['subject_id']);

        $edits = $this->mergeEdits($this->loadEdits($rec, $storage), $this->sanitizeEdits(['chapters' => [['key' => $chapterKey, 'chapter_id' => $curriculumChapterId]]]));
        $this->writeEdits($textbook, $rec, $storage, $edits);
        $summary = is_array($rec->textbook_summary) ? $rec->textbook_summary : [];
        if (isset($summary['stored']['chapters'][$chapterKey])) {
            $summary['stored']['chapters'][$chapterKey]['chapter_id'] = $curriculumChapterId;
            $summary['stored']['chapters'][$chapterKey]['mapped'] = true;
        }
        $rec->forceFill(['textbook_summary' => $summary])->save();
        $review = $this->review($textbook, $storage, $edits);
        $this->refreshSummary($rec->refresh(), $review['totals'], $review['textbook_status']);
        DocumentAuditService::log($textbook, 'textbook_chapter_mapped', $userId, ['chapter_key' => $chapterKey, 'from_chapter_id' => $own['id'], 'to_chapter_id' => $curriculumChapterId]);

        return $review;
    }

    /** @return list<string> tables whose rows hang off a chapter; backup copies are left alone */
    private function tablesWithChapter(): array
    {
        $fallback = ['topic_master', 'lms_concept', 'document_extractions', 'lms_concept_outcome', 'semantic_intelligence'];
        if (DB::getDriverName() !== 'mysql') {
            return array_values(array_filter($fallback, fn ($t) => Schema::hasTable($t) && Schema::hasColumn($t, 'chapter_id')));
        }
        $rows = DB::select('select table_name as t from information_schema.columns where table_schema = database() and column_name = ?', ['chapter_id']);
        $out = [];
        foreach ($rows as $r) {
            $t = (string) $r->t;
            if (!str_starts_with($t, 'bak_') && $t !== 'chapter_master') {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $edits */
    private function writeEdits(DocumentMaster $textbook, DocumentPdfExtraction $rec, DocumentStorageService $storage, array $edits): void
    {
        $json = json_encode($edits, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $path = sprintf('documents/extractions/%d/%d/v%d/%s/textbook-review.json', $textbook->sub_institute_id, $textbook->id, $rec->version_number, $rec->job_uuid);
        $file = $storage->putPrivate($path, $json);
        $rec->forceFill(['review_storage_path' => $file['storage_path'], 'review_sha256' => $file['checksum_sha256']])->save();
    }

    /**
     * Remembers what an approval stored as approved, so the review shows those items as approved and not as "ready" again.
     *
     * @param list<array<string,mixed>> $chapters the chapters as they were stored
     */
    private function recordApprovals(DocumentMaster $textbook, DocumentPdfExtraction $rec, DocumentStorageService $storage, array $chapters): void
    {
        $concepts = static fn (array $list): array => array_values(array_map(static fn ($c) => ['key' => $c['key'], 'approved' => true], array_filter($list, static fn ($c) => !empty($c['included']) && !empty($c['approved']))));
        $mark = [];
        foreach ($chapters as $ch) {
            if (!empty($ch['skip'])) {
                continue;
            }
            $topics = [];
            foreach ($ch['topics'] as $t) {
                $subs = [];
                foreach ($t['subtopics'] as $s) {
                    if (!empty($s['included']) && !empty($s['approved'])) {
                        $subs[] = ['key' => $s['key'], 'approved' => true, 'concepts' => $concepts($s['concepts'])];
                    }
                }
                if (!empty($t['included']) && !empty($t['approved'])) {
                    $topics[] = ['key' => $t['key'], 'approved' => true, 'concepts' => $concepts($t['concepts']), 'subtopics' => $subs];
                }
            }
            if ($topics !== []) {
                $mark[] = ['key' => $ch['key'], 'topics' => $topics];
            }
        }
        $this->writeEdits($textbook, $rec, $storage, $this->mergeEdits($this->loadEdits($rec, $storage), $this->sanitizeEdits(['chapters' => $mark])));
    }

    /** @param array<string,mixed> $totals */
    private function refreshSummary(DocumentPdfExtraction $rec, array $totals, ?string $computedStatus = null): void
    {
        $summary = is_array($rec->textbook_summary) ? $rec->textbook_summary : [];
        foreach ([
            'chapters_matched', 'chapters_unmatched', 'chapters_skipped',
            'chapters_stored', 'chapters_partially_stored', 'chapters_unstored',
            'review_items', 'approved_topics', 'approved_concepts',
            'stored_topics', 'stored_concepts',
            'remaining_unstored_topics', 'remaining_unstored_concepts',
            'remaining_approved_topics', 'remaining_approved_concepts',
            'pending_updates', 'db_topics', 'db_concepts',
        ] as $k) {
            $summary[$k] = $totals[$k] ?? null;
        }
        $update = ['textbook_summary' => $summary];
        if ($computedStatus !== null && !in_array($rec->textbook_status, ['structuring', 'storing', 'store_failed', 'structure_failed'], true)) {
            $update['textbook_status'] = $computedStatus;
        }
        $rec->forceFill($update)->save();
    }

    // ------------------------------------------------------------------ approve and store

    /** @return array<string,mixed> changes are read-only until the returned fingerprint is applied */
    public function previewApproval(DocumentMaster $textbook, DocumentStorageService $storage, bool $approveAllValidated, ?array $chapterKeys = null): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        if (!in_array($rec->status, ['completed', 'needs_review'], true) || !in_array($rec->textbook_status, ['awaiting_review', 'partially_stored', 'changes_pending', 'store_failed', 'stored'], true)) {
            throw new TextbookStoreException('The textbook is not ready to preview approval yet.', [], 409);
        }
        $this->assertTargetReady($ctx['target']);
        $chapters = $this->review($textbook, $storage)['chapters'];
        if ($approveAllValidated) {
            $chapters = $this->approveValidated($chapters, $chapterKeys);
        }
        $targetChapters = $chapterKeys === null
            ? $chapters
            : array_values(array_filter($chapters, fn ($chapter) => in_array($chapter['key'], $chapterKeys, true)));
        $this->assertSingleChapterScope($rec, $targetChapters);
        $this->assertConceptIntelligence($targetChapters);
        $errors = $this->validate($targetChapters);
        if ($errors !== []) {
            throw new TextbookStoreException('The review has problems that must be fixed before storing.', $errors);
        }

        return $this->persistence->preview($textbook, $ctx['target'], $targetChapters);
    }

    /** @return array{summary:array<string,mixed>,chapters:list<array<string,mixed>>} */
    public function approve(DocumentMaster $textbook, DocumentStorageService $storage, bool $approveAllValidated, ?int $userId, ?array $chapterKeys = null, ?string $previewFingerprint = null): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        if (!in_array($rec->status, ['completed', 'needs_review'], true) || !in_array($rec->textbook_status, ['awaiting_review', 'partially_stored', 'changes_pending', 'store_failed', 'stored'], true)) {
            throw new TextbookStoreException('The textbook is not ready to be approved yet.', [], 409);
        }
        $this->assertTargetReady($ctx['target']);
        $review = $this->review($textbook, $storage);
        $chapters = $review['chapters'];
        if ($approveAllValidated) {
            $chapters = $this->approveValidated($chapters, $chapterKeys);
        }
        $targetChapters = $chapterKeys === null
            ? $chapters
            : array_values(array_filter($chapters, fn ($c) => in_array($c['key'], $chapterKeys, true)));
        $this->assertSingleChapterScope($rec, $targetChapters);
        $this->assertConceptIntelligence($targetChapters);
        // Chapter-level approval: a chapter that is not being approved (still unmapped, say) must not block the others.
        $errors = $this->validate($targetChapters);
        if ($errors !== []) {
            throw new TextbookStoreException('The review has problems that must be fixed before storing.', $errors);
        }
        if ($previewFingerprint === null || $previewFingerprint === '') {
            throw new TextbookStoreException('Preview the proposed changes before approving this textbook.', [], 409);
        }
        $preview = $this->persistence->preview($textbook, $ctx['target'], $targetChapters);
        if (!hash_equals((string) $preview['fingerprint'], $previewFingerprint)) {
            throw new TextbookStoreException('The proposed changes are out of date. Review the latest proposal before approving again.', [], 409);
        }

        $previouslyStored = $this->storedCounts($rec);
        $prevStoredSummary = is_array($rec->textbook_summary) ? ($rec->textbook_summary['stored'] ?? []) : [];
        $prevChaptersMeta = is_array($prevStoredSummary['chapters'] ?? null) ? $prevStoredSummary['chapters'] : [];
        $prevItems = is_array($prevStoredSummary['items'] ?? null) ? $prevStoredSummary['items'] : [];

        $proposal = $this->loadProposal($rec, $storage);
        $md = $rec->markdown_storage_path ? PdfMarkdownPages::split($storage->get($rec->markdown_storage_path)) : [];
        $previousStatus = $rec->textbook_status;
        $rec->forceFill(['textbook_status' => 'storing'])->save();
        try {
            $result = $this->persistence->persist($textbook, $ctx['target'], $targetChapters, $md, $userId, $previewFingerprint);
        } catch (TextbookStoreException $e) {
            if ($e->status === 409) {
                $rec->forceFill(['textbook_status' => $previousStatus])->save();
            } else {
                $this->fail($rec, $e->getMessage());
                DocumentAuditService::log($textbook, 'textbook_store_failed', $userId, ['reason' => mb_substr($e->getMessage(), 0, 300)]);
            }
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->fail($rec, 'Storing failed and nothing was saved.');
            throw new TextbookStoreException('Storing failed and nothing was saved.', [], 500);
        }

        $this->recordApprovals($textbook, $rec, $storage, $targetChapters);

        // Clear intelligence_edits that were just persisted for stored concepts in $targetChapters so pending_updates clears cleanly.
        $this->clearPersistedIntelligenceEdits($textbook, $rec, $storage, $targetChapters, $result['items']);

        $stored = [];
        foreach ($chapters as $ch) {
            $key = (string) $ch['key'];
            $c = $result['chapters'][$key] ?? null;
            if ($c === null || ($c['status'] ?? '') === 'nothing_approved') {
                if (isset($prevChaptersMeta[$key])) {
                    $stored[$key] = $prevChaptersMeta[$key];
                } elseif (isset($previouslyStored[$key])) {
                    $stored[$key] = ['chapter_id' => null, 'extraction_id' => null] + $previouslyStored[$key];
                }
                continue;
            }
            $stored[$key] = [
                'chapter_id' => $c['chapter_id'] ?? null, 'extraction_id' => $c['extraction_id'] ?? null, 'mapped' => $c['mapped'] ?? true,
                'topics' => $c['topics'] ?? 0, 'subtopics' => $c['subtopics'] ?? 0, 'concepts' => $c['concepts'] ?? 0,
            ];
        }
        $mergedItems = $prevItems;
        foreach ((array) ($result['items'] ?? []) as $key => $it) {
            $mergedItems[$key] = $it;
        }
        $mergedSuggestions = array_values(array_filter(
            (array) ($prevStoredSummary['outcome_suggestions'] ?? []),
            fn ($sg) => !in_array((int) ($sg['chapter_id'] ?? 0), array_values(array_filter(array_map(fn ($c) => (int) ($c['chapter_id'] ?? 0), $result['chapters']))), true)
        ));
        $mergedSuggestions = array_merge($mergedSuggestions, (array) ($result['outcome_suggestions'] ?? []));

        $targetMeta = ($rec->parent_document_id === null && is_array($rec->textbook_summary['target'] ?? null))
            ? ['target' => $rec->textbook_summary['target']]
            : [];

        // Recompute review & counts directly from actual DB rows so summary and textbook_status always match reality.
        $rec->forceFill([
            'textbook_summary' => array_merge($this->summaryOfProposal($proposal), $targetMeta, [
                'stored' => [
                    'chapters' => $stored,
                    'created' => $result['created'],
                    'matched' => $result['matched'],
                    'outcome_links' => $result['outcome_links'],
                    'outcome_suggestions' => $mergedSuggestions,
                    'items' => $mergedItems,
                    'at' => now()->toIso8601String(),
                ],
            ]),
        ])->save();

        $afterReview = $this->review($textbook, $storage);
        $afterTotals = $afterReview['totals'];
        $finalStatus = $afterReview['textbook_status'];
        $summary = array_merge($this->summaryOfProposal($proposal), $targetMeta, [
            'db_topics' => $afterTotals['db_topics'],
            'db_concepts' => $afterTotals['db_concepts'],
            'chapters_matched' => $afterTotals['chapters_matched'],
            'chapters_unmatched' => $afterTotals['chapters_unmatched'],
            'chapters_skipped' => $afterTotals['chapters_skipped'],
            'chapters_stored' => $afterTotals['chapters_stored'],
            'chapters_partially_stored' => $afterTotals['chapters_partially_stored'],
            'chapters_unstored' => $afterTotals['chapters_unstored'],
            'review_items' => $afterTotals['review_items'],
            'approved_topics' => $afterTotals['approved_topics'],
            'approved_concepts' => $afterTotals['approved_concepts'],
            'stored_topics' => $afterTotals['stored_topics'] ?? 0,
            'stored_concepts' => $afterTotals['stored_concepts'] ?? 0,
            'remaining_unstored_topics' => $afterTotals['remaining_unstored_topics'],
            'remaining_unstored_concepts' => $afterTotals['remaining_unstored_concepts'],
            'remaining_approved_topics' => $afterTotals['remaining_approved_topics'],
            'remaining_approved_concepts' => $afterTotals['remaining_approved_concepts'],
            'pending_updates' => $afterTotals['pending_updates'],
            'stored' => [
                'chapters' => $stored,
                'created' => $result['created'],
                'matched' => $result['matched'],
                'outcome_links' => $result['outcome_links'],
                'outcome_suggestions' => $mergedSuggestions,
                'items' => $mergedItems,
                'at' => now()->toIso8601String(),
            ],
        ]);
        $rec->forceFill(['textbook_status' => $finalStatus, 'textbook_summary' => $summary, 'textbook_stored_at' => now()])->save();
        $docProc = $finalStatus === 'stored' ? 'done' : 'ready_for_review';
        DB::table('document_master')->where('id', $textbook->id)->update(['processing_status' => $docProc, 'updated_at' => now()]);
        DocumentAuditService::log($textbook, 'textbook_stored', $userId, ['created' => $result['created'], 'matched' => $result['matched'], 'outcome_links' => $result['outcome_links'], 'status' => $finalStatus]);

        $out = [];
        foreach ($result['chapters'] as $key => $c) {
            $out[] = ['key' => $key] + $c;
        }

        return ['summary' => $this->summaryFor($rec), 'chapters' => $out, 'textbook_status' => $finalStatus];
    }

    private function fail(DocumentPdfExtraction $rec, string $reason): void
    {
        $summary = is_array($rec->textbook_summary) ? $rec->textbook_summary : [];
        $summary['error'] = mb_substr($reason, 0, 500);
        $rec->forceFill(['textbook_status' => 'store_failed', 'textbook_summary' => $summary])->save();
    }

    /**
     * Approve every included item with a usable name and source evidence, including items flagged for human review.
     * This action is an explicit reviewer approval; concepts are approved only under an approved parent.
     *
     * @param list<array<string,mixed>> $chapters @return list<array<string,mixed>>
     */
    private function approveValidated(array $chapters, ?array $onlyChapters = null): array
    {
        foreach ($chapters as &$ch) {
            if ($onlyChapters !== null && !in_array($ch['key'], $onlyChapters, true)) {
                continue; // chapter-level approval: other chapters keep only what was approved by hand
            }
            if (!empty($ch['skip'])) {
                continue;
            }
            foreach ($ch['topics'] as &$t) {
                $this->approveIfValid($t);
                foreach ($t['concepts'] as &$c) {
                    $this->approveIfValid($c, !empty($t['approved']));
                }
                unset($c);
                foreach ($t['subtopics'] as &$s) {
                    $this->approveIfValid($s, !empty($t['approved']));
                    foreach ($s['concepts'] as &$c) {
                        $this->approveIfValid($c, !empty($s['approved']));
                    }
                    unset($c);
                }
                unset($s);
            }
            unset($t);
        }
        unset($ch);

        return $chapters;
    }

    /** @param array<string,mixed> $item */
    private function approveIfValid(array &$item, bool $parentApproved = true): void
    {
        if ($parentApproved && !empty($item['included']) && trim((string) ($item['name'] ?? '')) !== '' && !empty($item['evidence'])
            && empty($item['needs_review'])) {
            $item['approved'] = true;
        }
    }

    /** @param list<array<string,mixed>> $chapters @return array<string,list<string>> */
    private function validate(array $chapters): array
    {
        $errors = [];
        $any = false;
        foreach ($chapters as $ch) {
            $k = $ch['key'];
            // Without the origin columns a chapter cannot be stored before it is mapped (see TextbookChapterOrigin).
            if (!$ch['skip'] && $ch['mapping']['chapter_id'] === null && !TextbookChapterOrigin::supported()) {
                $errors[$k][] = 'Map this chapter to a curriculum chapter, or skip it.';
            }
            if ($ch['skip']) {
                continue;
            }
            foreach ($ch['topics'] as $t) {
                $tOk = $t['included'] && $t['approved'];
                $any = $any || $tOk;
                $this->checkName($t, self::MAX_NAME, $k, $errors);
                foreach ($t['concepts'] as $c) {
                    $this->checkConcept($c, $tOk, $t['name'], $k, $errors);
                }
                foreach ($t['subtopics'] as $s) {
                    $sOk = $s['included'] && $s['approved'];
                    if ($sOk && !$tOk) {
                        $errors[$k][] = 'Subtopic "' . $s['name'] . '" is approved but its topic "' . $t['name'] . '" is not.';
                    }
                    $this->checkName($s, self::MAX_NAME, $k, $errors);
                    foreach ($s['concepts'] as $c) {
                        $this->checkConcept($c, $sOk && $tOk, $s['name'], $k, $errors);
                    }
                }
            }
        }
        if (!$any && $errors === []) {
            $errors['_'][] = 'Nothing is approved yet. Approve at least one topic with its concepts.';
        }

        return $errors;
    }

    /** @param array<string,mixed> $c @param array<string,list<string>> $errors */
    private function checkConcept(array $c, bool $parentOk, string $parentName, string $k, array &$errors): void
    {
        if (!($c['included'] && $c['approved'])) {
            return;
        }
        if (!$parentOk) {
            $errors[$k][] = 'Concept "' . $c['name'] . '" is approved but "' . $parentName . '" is not approved or is excluded.';
        }
        $this->checkName($c, self::MAX_CONCEPT_NAME, $k, $errors);
        if (empty($c['evidence']) || empty($c['page'])) {
            $errors[$k][] = 'Concept "' . $c['name'] . '" has no source evidence, so it cannot be stored.';
        }
    }

    /** @param array<string,mixed> $item @param array<string,list<string>> $errors */
    private function checkName(array $item, int $max, string $k, array &$errors): void
    {
        $n = trim((string) $item['name']);
        if ($item['included'] && $item['approved'] && ($n === '' || mb_strlen($n) > $max)) {
            $errors[$k][] = 'A name is empty or longer than ' . $max . ' characters: "' . mb_substr($n, 0, 40) . '".';
        }
    }

    /** @param list<array<string,mixed>> $chapters */
    private function countApproved(array $chapters, bool $concepts): int
    {
        $n = 0;
        foreach ($chapters as $ch) {
            if ($ch['skip']) {
                continue;
            }
            foreach ($ch['topics'] as $t) {
                if ($concepts) {
                    $n += count(array_filter($t['concepts'], fn ($c) => $c['included'] && $c['approved']));
                } else {
                    $n += ($t['included'] && $t['approved']) ? 1 : 0;
                }
                foreach ($t['subtopics'] as $s) {
                    if ($concepts) {
                        $n += count(array_filter($s['concepts'], fn ($c) => $c['included'] && $c['approved']));
                    } else {
                        $n += ($s['included'] && $s['approved']) ? 1 : 0;
                    }
                }
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------ existing and stored data

    public static function uiStageFromStatus(string $status): string
    {
        return match ($status) {
            'stored' => 'fully_stored',
            'partially_stored' => 'partially_stored',
            'changes_pending' => 'changes_pending',
            'storing' => 'storing',
            'store_failed', 'structure_failed' => 'failed',
            default => 'ready_for_review',
        };
    }

    /**
     * Reads the actual stored topics and concepts owned by this textbook directly from topic_master and lms_concept,
     * grouped by textbook_chapter_key and keyed by textbook_item_key.
     *
     * @return array<string,array{chapter_id:?int,topics:array<string,array<string,mixed>>,concepts:array<string,array<string,mixed>>}>
     */
    private function actualStoredByChapter(DocumentMaster $textbook): array
    {
        if (!Schema::hasColumn('topic_master', 'textbook_document_id') || !Schema::hasColumn('lms_concept', 'textbook_document_id')) {
            return [];
        }
        $tenant = (int) $textbook->sub_institute_id;
        $docId = (int) $textbook->id;
        $out = [];

        $topics = DB::table('topic_master')
            ->where('sub_institute_id', $tenant)
            ->where('textbook_document_id', $docId)
            ->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))
            ->get(['id', 'chapter_id', 'main_topic_id', 'name', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order']);

        foreach ($topics as $t) {
            $ck = (string) ($t->textbook_chapter_key ?? '');
            $ik = (string) ($t->textbook_item_key ?? '');
            if ($ck === '' || $ik === '') {
                continue;
            }
            $out[$ck] ??= ['chapter_id' => (int) $t->chapter_id, 'topics' => [], 'concepts' => []];
            $out[$ck]['topics'][$ik] = [
                'id' => (int) $t->id,
                'chapter_id' => (int) $t->chapter_id,
                'main_topic_id' => (int) $t->main_topic_id,
                'name' => (string) $t->name,
                'textbook_parent_key' => $t->textbook_parent_key,
                'textbook_order' => $t->textbook_order !== null ? (int) $t->textbook_order : null,
            ];
        }

        $concepts = DB::table('lms_concept')
            ->where('sub_institute_id', $tenant)
            ->where('textbook_document_id', $docId)
            ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
            ->get(['id', 'chapter_id', 'topic_id', 'name', 'description', 'definition', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order']);

        foreach ($concepts as $c) {
            $ck = (string) ($c->textbook_chapter_key ?? '');
            $ik = (string) ($c->textbook_item_key ?? '');
            if ($ck === '' || $ik === '') {
                continue;
            }
            $out[$ck] ??= ['chapter_id' => (int) $c->chapter_id, 'topics' => [], 'concepts' => []];
            $out[$ck]['concepts'][$ik] = [
                'id' => (int) $c->id,
                'chapter_id' => (int) $c->chapter_id,
                'topic_id' => $c->topic_id !== null ? (int) $c->topic_id : null,
                'name' => (string) $c->name,
                'description' => $c->description,
                'definition' => $c->definition,
                'textbook_parent_key' => $c->textbook_parent_key,
                'textbook_order' => $c->textbook_order !== null ? (int) $c->textbook_order : null,
            ];
        }

        return $out;
    }

    /**
     * Checks whether stored concepts have intelligence edits that have not yet been written to semantic_intelligence,
     * so `dirty_vs_db` and `pending_updates` stay accurate without losing persisted intelligence decisions.
     *
     * @param array{chapters:list<array<string,mixed>>,totals:array<string,mixed>} $a
     */
    private function attachIntelligencePendingUpdates(array &$a): void
    {
        if (!Schema::hasTable('semantic_intelligence')) {
            return;
        }
        $chapterIds = [];
        foreach ($a['chapters'] as $ch) {
            $id = ($ch['mapping']['chapter_id'] ?? null) ?? ($ch['own_chapter_id'] ?? null);
            if ($id !== null) {
                $chapterIds[(int) $id] = true;
            }
        }
        $hashesByConcept = [];
        if ($chapterIds !== []) {
            foreach (DB::table('semantic_intelligence')->whereIn('chapter_id', array_keys($chapterIds))->get(['chapter_id', 'full_intelegance_json']) as $row) {
                $blob = is_string($row->full_intelegance_json ?? null) ? json_decode($row->full_intelegance_json, true) : null;
                foreach ((array) ($blob['concepts'] ?? []) as $entry) {
                    $cid = (int) ($entry['concept']['concept_id'] ?? 0);
                    if ($cid > 0) {
                        $hashesByConcept[$cid] = $entry['textbook_source']['edits_hash'] ?? null;
                    }
                }
            }
        }
        $totalPending = 0;
        foreach ($a['chapters'] as &$ch) {
            $chapterPending = 0;
            foreach ($ch['topics'] as &$t) {
                if (!empty($t['stored']) && !empty($t['dirty_vs_db'])) {
                    $chapterPending++;
                }
                foreach ($t['concepts'] as &$c) {
                    $this->syncConceptIntelDirtyFlag($c, $hashesByConcept);
                    if (!empty($c['stored']) && !empty($c['dirty_vs_db'])) {
                        $chapterPending++;
                    }
                }
                unset($c);
                foreach ($t['subtopics'] as &$s) {
                    if (!empty($s['stored']) && !empty($s['dirty_vs_db'])) {
                        $chapterPending++;
                    }
                    foreach ($s['concepts'] as &$c) {
                        $this->syncConceptIntelDirtyFlag($c, $hashesByConcept);
                        if (!empty($c['stored']) && !empty($c['dirty_vs_db'])) {
                            $chapterPending++;
                        }
                    }
                    unset($c);
                }
                unset($s);
            }
            unset($t);
            $ch['coverage']['pending_updates'] = $chapterPending;
            $totalPending += $chapterPending;
        }
        unset($ch);
        $a['totals']['pending_updates'] = $totalPending;
    }

    /** @param array<string,mixed> $c @param array<int,?string> $hashesByConcept */
    private function syncConceptIntelDirtyFlag(array &$c, array $hashesByConcept): void
    {
        if (empty($c['stored']) || empty($c['stored_id'])) {
            return;
        }
        $edits = $c['intelligence_edits'] ?? [];
        if ($edits === []) {
            return;
        }
        $currentHash = sha1(json_encode($edits, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $storedHash = $hashesByConcept[(int) $c['stored_id']] ?? null;
        if ($storedHash !== null && hash_equals($storedHash, $currentHash)) {
            // Structural/text fields might still be dirty; intelligence itself is already synced.
            return;
        }
        $c['dirty_vs_db'] = true;
    }

    /** @param array{chapters:list<array<string,mixed>>,totals:array<string,mixed>} $assembled */
    private function computeTextbookStatus(array $assembled): string
    {
        $totalStored = 0;
        $activeChapters = 0;
        $storedChapters = 0;
        foreach ($assembled['chapters'] as $ch) {
            $cov = $ch['coverage'];
            $totalStored += (int) ($cov['stored'] ?? 0);
            if (!empty($ch['skip'])) {
                continue;
            }
            if ((int) ($cov['included_topics'] ?? 0) + (int) ($cov['included_concepts'] ?? 0) === 0) {
                continue;
            }
            $activeChapters++;
            if (($cov['storage_status'] ?? 'not_stored') === 'stored') {
                $storedChapters++;
            }
        }
        $pendingUpdates = (int) ($assembled['totals']['pending_updates'] ?? 0);
        if ($totalStored === 0) {
            return 'awaiting_review';
        }
        if ($pendingUpdates > 0) {
            return 'changes_pending';
        }
        if ($activeChapters > 0 && $storedChapters === $activeChapters) {
            return 'stored';
        }

        return 'partially_stored';
    }

    private function clearPersistedIntelligenceEdits(DocumentMaster $textbook, DocumentPdfExtraction $rec, DocumentStorageService $storage, array $targetChapters, array $items): void
    {
        // Intelligence edits remain in textbook-review.json so reload keeps teacher edits/decisions; sync is tracked via edits_hash.
    }

    /**
     * @param list<int> $chapterIds
     * @return array<int,array{topics:list<array{id:int,name:string,main_topic_id:int}>,concepts:list<array{id:int,name:string,topic_id:?int}>}>
     */
    private function existingIndex(array $chapterIds): array
    {
        $out = [];
        foreach ($chapterIds as $id) {
            $out[(int) $id] = ['topics' => [], 'concepts' => []];
        }
        if ($chapterIds === []) {
            return $out;
        }
        // Visible rows only, the same rule storing uses, so the preview never promises a match storing would not make.
        foreach (DB::table('topic_master')->whereIn('chapter_id', $chapterIds)->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))->get(['id', 'chapter_id', 'name', 'main_topic_id']) as $r) {
            $out[(int) $r->chapter_id]['topics'][] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'main_topic_id' => (int) $r->main_topic_id];
        }
        foreach (DB::table('lms_concept')->whereIn('chapter_id', $chapterIds)->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))->get(['id', 'chapter_id', 'name', 'topic_id']) as $r) {
            $out[(int) $r->chapter_id]['concepts'][] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'topic_id' => $r->topic_id !== null ? (int) $r->topic_id : null];
        }

        return $out;
    }

    /**
     * Adds what the database holds for each mapped chapter, read from the same rows Course Master reads. The "stored"
     * numbers in coverage describe what this textbook's last approval wrote; these describe the whole chapter, whoever
     * wrote it. They are kept apart so neither is mistaken for the other.
     *
     * @param array{chapters:list<array<string,mixed>>,totals:array<string,mixed>} $a edited in place
     */
    private function attachDatabaseCounts(array &$a): void
    {
        $ids = [];
        foreach ($a['chapters'] as $c) {
            $id = ($c['mapping']['chapter_id'] ?? null) ?? ($c['own_chapter_id'] ?? null);
            if (empty($c['skip']) && $id !== null) {
                $ids[] = (int) $id;
            }
        }
        $inventory = (new TextbookChapterInventory())->forChapters($ids);
        $topics = $concepts = 0;
        $counted = [];
        foreach ($a['chapters'] as &$c) {
            $id = (int) (($c['mapping']['chapter_id'] ?? null) ?? ($c['own_chapter_id'] ?? 0));
            $c['database'] = $inventory[$id] ?? null;
            if ($c['database'] !== null && !isset($counted[$id])) {
                $counted[$id] = true;
                $topics += $c['database']['topics'];
                $concepts += $c['database']['concepts'];
            }
        }
        unset($c);
        $a['totals']['db_topics'] = $ids === [] ? null : $topics;
        $a['totals']['db_concepts'] = $ids === [] ? null : $concepts;
    }

    /** @return array<string,array<string,int>> per chapter key, what the last approval stored */
    private function storedCounts(DocumentPdfExtraction $rec): array
    {
        $s = is_array($rec->textbook_summary) ? ($rec->textbook_summary['stored']['chapters'] ?? []) : [];
        $out = [];
        foreach ((array) $s as $key => $c) {
            $out[(string) $key] = ['topics' => (int) ($c['topics'] ?? 0), 'subtopics' => (int) ($c['subtopics'] ?? 0), 'concepts' => (int) ($c['concepts'] ?? 0)];
        }

        return $out;
    }

    // ------------------------------------------------------------------ list and tree

    /** @return array<string,int|null> TextbookSummary */
    public function summaryFor(DocumentPdfExtraction $rec): array
    {
        $s = is_array($rec->textbook_summary) ? $rec->textbook_summary : [];
        $keys = [
            'chapters_detected', 'chapters_matched', 'chapters_unmatched', 'chapters_skipped',
            'chapters_stored', 'chapters_partially_stored', 'chapters_unstored',
            'topics', 'subtopics', 'concepts', 'review_items', 'approved_topics', 'approved_concepts',
            'stored_topics', 'stored_concepts', 'remaining_unstored_topics', 'remaining_unstored_concepts',
            'remaining_approved_topics', 'remaining_approved_concepts', 'pending_updates',
            'db_topics', 'db_concepts',
        ];
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = isset($s[$k]) ? (int) $s[$k] : null;
        }

        return $out;
    }

    /**
     * Textbooks filed under a curriculum document, newest first.
     *
     * @return list<array<string,mixed>> TextbookRow
     */
    public function listFor(DocumentMaster $curriculum): array
    {
        $recs = DocumentPdfExtraction::where('pipeline', 'textbook')->where('parent_document_id', $curriculum->id)
            ->where('sub_institute_id', $curriculum->sub_institute_id)->orderByDesc('id')->get()->unique('document_id');

        return $this->hydrateTextbookRows($recs, (int) $curriculum->sub_institute_id);
    }

    /**
     * Standalone textbooks uploaded directly (not attached to a curriculum document), newest first.
     *
     * @return list<array<string,mixed>> TextbookRow
     */
    public function listStandalone(int $tenantId): array
    {
        $recs = DocumentPdfExtraction::where('pipeline', 'textbook')->whereNull('parent_document_id')
            ->where('sub_institute_id', $tenantId)->orderByDesc('id')->get()->unique('document_id');

        return $this->hydrateTextbookRows($recs, $tenantId);
    }

    /**
     * @param \Illuminate\Support\Collection<int,DocumentPdfExtraction> $recs
     * @return list<array<string,mixed>>
     */
    private function hydrateTextbookRows($recs, int $tenantId): array
    {
        if ($recs->isEmpty()) {
            return [];
        }
        $docs = DocumentMaster::whereIn('id', $recs->pluck('document_id'))->where('sub_institute_id', $tenantId)->get()->keyBy('id');
        $rows = [];
        $reviewable = ['awaiting_review', 'partially_stored', 'changes_pending', 'store_failed', 'stored'];
        $rebuildable = ['awaiting_review', 'partially_stored', 'changes_pending', 'stored'];
        foreach ($recs as $rec) {
            $d = $docs[$rec->document_id] ?? null;
            if (!$d) {
                continue; // deleted
            }
            $stage = self::uiStage($rec, (string) $d->processing_status);
            $api = $rec->toApiSummary();
            $target = is_array($rec->textbook_summary) && is_array($rec->textbook_summary['target'] ?? null)
                ? $rec->textbook_summary['target']
                : null;
            $rows[] = [
                'id' => (int) $d->id, 'title' => (string) $d->title, 'file_name' => (string) $d->original_file_name, 'size' => (int) $d->size,
                'uploaded_at' => $d->created_at?->toIso8601String(), 'stage' => $stage,
                'progress_percent' => $rec->progress_percent !== null ? (int) $rec->progress_percent : null,
                'processed_pages' => $rec->processed_pages !== null ? (int) $rec->processed_pages : null,
                'total_pages' => $rec->total_pages !== null ? (int) $rec->total_pages : null,
                'error' => $rec->textbook_summary['error'] ?? $rec->failure_reason ?? $d->processing_error,
                'can_retry' => $api['can_retry'] || $rec->textbook_status === 'structure_failed',
                'can_cancel' => $api['can_cancel'],
                'can_review' => in_array($rec->textbook_status, $reviewable, true),
                'can_rebuild' => in_array($rec->textbook_status, $rebuildable, true) && $rec->json_storage_path !== null && $rec->structure_storage_path !== null,
                'can_download' => true,
                'target' => $target ? [
                    'standard_id' => isset($target['standard_id']) ? (int) $target['standard_id'] : null,
                    'standard_name' => $target['standard_name'] ?? null,
                    'subject_id' => isset($target['subject_id']) ? (int) $target['subject_id'] : null,
                    'subject_name' => $target['subject_name'] ?? null,
                    'syear' => isset($target['syear']) ? (int) $target['syear'] : null,
                ] : null,
                'extraction' => $api,
                'summary' => $rec->textbook_summary !== null || $rec->textbook_status !== null ? $this->summaryFor($rec) : null,
            ];
        }

        return $rows;
    }

    /**
     * What this textbook stored, read back from the database (works for partially stored, changes pending, and fully stored textbooks).
     *
     * @return array{chapters:list<array<string,mixed>>}
     */
    public function tree(DocumentMaster $textbook): array
    {
        $ctx = $this->context($textbook);
        $rec = $ctx['rec'];
        $actual = $this->actualStoredByChapter($textbook);
        if ($actual === [] && !in_array($rec->textbook_status, ['stored', 'partially_stored', 'changes_pending'], true)) {
            return ['chapters' => []];
        }
        $items = is_array($rec->textbook_summary) ? ($rec->textbook_summary['stored']['items'] ?? []) : [];
        $chapterKeys = is_array($rec->textbook_summary['stored']['chapters'] ?? null) ? $rec->textbook_summary['stored']['chapters'] : [];

        // Which textbooks of this curriculum each concept came from (or just this textbook if standalone).
        $siblingsQuery = DocumentPdfExtraction::where('pipeline', 'textbook')
            ->whereIn('textbook_status', ['stored', 'partially_stored', 'changes_pending']);
        $siblings = $ctx['parent'] !== null
            ? $siblingsQuery->where('parent_document_id', $ctx['parent']->id)->get(['document_id', 'textbook_summary'])
            : $siblingsQuery->where('document_id', $textbook->id)->get(['document_id', 'textbook_summary']);
        $origin = [];
        foreach ($siblings as $s) {
            foreach ((array) ($s->textbook_summary['stored']['items'] ?? []) as $ch) {
                foreach ((array) ($ch['concepts'] ?? []) as $c) {
                    $origin[(int) $c['id']][] = (int) $s->document_id;
                }
            }
        }
        if (Schema::hasColumn('lms_concept', 'textbook_document_id')) {
            foreach (DB::table('lms_concept')->where('textbook_document_id', $textbook->id)->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))->pluck('id') as $cid) {
                $origin[(int) $cid][] = (int) $textbook->id;
            }
        }

        $allKeys = array_values(array_unique(array_merge(array_keys($actual), array_keys($items))));
        $out = [];
        foreach ($allKeys as $key) {
            $it = $items[$key] ?? ['topics' => [], 'concepts' => []];
            $dbCh = $actual[$key] ?? ['chapter_id' => null, 'topics' => [], 'concepts' => []];
            $meta = $chapterKeys[$key] ?? [];
            $chapterId = (int) ($dbCh['chapter_id'] ?? $meta['chapter_id'] ?? 0);
            if ($chapterId === 0) {
                continue;
            }
            $ownTopics = array_flip(array_unique(array_merge(
                array_map('intval', array_column((array) ($it['topics'] ?? []), 'id')),
                array_map('intval', array_column($dbCh['topics'], 'id'))
            )));
            $conceptIds = array_values(array_unique(array_merge(
                array_map('intval', array_column((array) ($it['concepts'] ?? []), 'id')),
                array_map('intval', array_column($dbCh['concepts'], 'id'))
            )));
            $ownConcepts = array_flip($conceptIds);
            // The chapter as the database holds it (the rows Course Master lists), not only what this run touched, so a
            // topic the curriculum or another source stored is never missing from the tree and the counts agree with Course Master.
            $topicRows = DB::table('topic_master')->where('chapter_id', $chapterId)
                ->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))
                ->orderByRaw('CASE WHEN textbook_document_id IS NULL THEN 0 ELSE 1 END')
                ->orderBy('textbook_document_id')->orderBy('textbook_chapter_key')->orderBy('textbook_order')
                ->orderBy('topic_sort_order')->orderBy('id')
                ->get(['id', 'name', 'main_topic_id', 'source_evidence'])->keyBy('id');
            $conceptRows = DB::table('lms_concept')->where('chapter_id', $chapterId)
                ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
                ->orderBy('topic_id')->orderBy('textbook_order')->orderBy('id')
                ->get(['id', 'name', 'description', 'definition', 'source_evidence', 'topic_id'])->keyBy('id');
            $pageOf = [];
            foreach ((array) ($it['concepts'] ?? []) as $c) {
                $pageOf[(int) $c['id']] = $c['page'] ?? null;
            }

            $mkConcept = fn ($r) => [
                'id' => (int) $r->id, 'name' => (string) $r->name, 'description' => $r->description, 'definition' => $r->definition,
                'source_evidence' => $r->source_evidence, 'page' => $pageOf[(int) $r->id] ?? null, 'textbook_ids' => array_values(array_unique($origin[(int) $r->id] ?? [])),
                'source' => TextbookChapterInventory::conceptSource($r->source_evidence), 'from_this_textbook' => isset($ownConcepts[(int) $r->id]),
            ];
            $byTopic = [];
            foreach ($conceptRows as $r) {
                $byTopic[(int) $r->topic_id][] = $mkConcept($r);
            }
            $topicList = [];
            $placed = [];
            foreach ($topicRows->where('main_topic_id', 0) as $t) {
                $subs = [];
                foreach ($topicRows->where('main_topic_id', $t->id) as $s) {
                    $placed[(int) $s->id] = true;
                    $subs[] = [
                        'id' => (int) $s->id, 'name' => (string) $s->name, 'concept_count' => count($byTopic[(int) $s->id] ?? []), 'concepts' => $byTopic[(int) $s->id] ?? [],
                        'source' => TextbookChapterInventory::topicSource($s->source_evidence), 'from_this_textbook' => isset($ownTopics[(int) $s->id]),
                    ];
                }
                $placed[(int) $t->id] = true;
                $direct = $byTopic[(int) $t->id] ?? [];
                $topicList[] = [
                    'id' => (int) $t->id, 'name' => (string) $t->name,
                    'concept_count' => count($direct) + array_sum(array_column($subs, 'concept_count')),
                    'subtopics' => $subs, 'concepts' => $direct,
                    'source' => TextbookChapterInventory::topicSource($t->source_evidence), 'from_this_textbook' => isset($ownTopics[(int) $t->id]),
                ];
            }
            // A concept whose topic is missing or hidden still shows in Course Master; list it so the totals add up.
            $orphans = [];
            foreach ($conceptRows as $r) {
                if (!isset($placed[(int) $r->topic_id])) {
                    $orphans[] = $mkConcept($r);
                }
            }
            if ($orphans !== []) {
                $topicList[] = ['id' => 0, 'name' => 'Concepts without a topic', 'concept_count' => count($orphans), 'subtopics' => [], 'concepts' => $orphans, 'source' => 'other', 'from_this_textbook' => false];
            }
            $chapterName = (string) (DB::table('chapter_master')->where('id', $chapterId)->value('chapter_name') ?? '');
            $outcomes = [];
            if ($conceptIds !== [] && Schema::hasTable('lms_concept_outcome')) {
                foreach (DB::table('lms_concept_outcome')->whereIn('concept_id', $conceptIds)->orderBy('concept_id')->get(['concept_id', 'outcome_code', 'outcome_type', 'match_score', 'competency_code']) as $o) {
                    $outcomes[] = [
                        'concept_id' => (int) $o->concept_id, 'concept' => (string) ($conceptRows[(int) $o->concept_id]->name ?? ''), 'code' => (string) $o->outcome_code,
                        'type' => (string) $o->outcome_type, 'score' => $o->match_score !== null ? (float) $o->match_score : null, 'competency_code' => $o->competency_code,
                    ];
                }
            }
            // Weaker matches were never written; they stay here for a person to look at.
            $suggestions = array_values(array_filter((array) ($rec->textbook_summary['stored']['outcome_suggestions'] ?? []), fn ($sg) => (int) ($sg['chapter_id'] ?? 0) === $chapterId));
            $out[] = [
                'outcomes' => $outcomes, 'outcome_suggestions' => $suggestions,
                'chapter_id' => $chapterId, 'chapter_key' => $key, 'name' => $chapterName,
                // Whole chapter, as Course Master counts it (topics + subtopics = its topic rows). The textbook's own share is separate.
                'topics' => $topicRows->where('main_topic_id', 0)->count(), 'subtopics' => $topicRows->where('main_topic_id', '!=', 0)->count(), 'concepts' => $conceptRows->count(),
                'textbook_topics' => count(array_intersect_key($ownTopics, $topicRows->all())), 'textbook_concepts' => count(array_intersect_key($ownConcepts, $conceptRows->all())),
                'topic_list' => $topicList,
            ];
        }

        return ['chapters' => $out];
    }
}
