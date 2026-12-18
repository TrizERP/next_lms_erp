<?php

namespace App\Services\Documents\Textbook;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Stores the approved topics, subtopics and concepts of a textbook in the existing tables.
 *
 *   document_extractions   one 'Chapter' row per stored chapter (the chapter text), keyed by content hash
 *   topic_master           topics (main_topic_id = 0) and subtopics (main_topic_id = the topic)
 *   lms_concept            concepts, linked to the topic or subtopic they sit under
 *   lms_concept_outcome    only when a learning outcome is matched with a strict rule
 *
 * Curriculum and AI rows are never matched by name. A textbook item is reused only by its source-document key, or by
 * an unambiguous legacy manifest id with matching extraction provenance, exact name and page. Legacy records without
 * that proof remain untouched. Everything runs in one transaction behind a named lock and is read back before commit.
 */
final class TextbookPersistenceService
{
    /** @var array<string,list<string>> */
    private array $columns = [];

    public function __construct(private readonly TextbookIntelligenceService $intelligence = new TextbookIntelligenceService())
    {
    }

    /**
     * @param array{standard_id:int,standard_name:?string,subject_id:int,subject_name:?string,syear:int,curriculum_id:?int} $target
     * @param list<array<string,mixed>> $chapters review chapters (assembler output), approved items only are stored
     * @param array<int,string> $pageMarkdown page number => that page's Markdown
     * @return array<string,mixed>
     */
    public function preview(DocumentMaster $doc, array $target, array $chapters): array
    {
        $this->assertOriginSchema();

        return $this->previewPlan((int) $doc->sub_institute_id, (int) $doc->id, $target, $chapters);
    }

    public function persist(DocumentMaster $doc, array $target, array $chapters, array $pageMarkdown, ?int $userId, string $expectedFingerprint): array
    {
        $this->assertOriginSchema();
        $tenant = (int) $doc->sub_institute_id;
        $lock = sprintf('tb:%d:%d:%d:%d', $tenant, $target['standard_id'], $target['subject_id'], $target['syear']);
        $this->acquireLock($lock);
        try {
            $result = DB::transaction(function () use ($doc, $target, $chapters, $pageMarkdown, $userId, $expectedFingerprint, $tenant) {
                $current = $this->previewPlan($tenant, (int) $doc->id, $target, $chapters);
                if (!hash_equals((string) $current['fingerprint'], $expectedFingerprint)) {
                    throw new TextbookStoreException('The proposed changes are out of date. Review the latest proposal before approving again.', [], 409);
                }

                return $this->run($doc, $target, $chapters, $pageMarkdown, $userId, $current['adoptions'] ?? []);
            });
            // After the commit, so Course Master never rebuilds from rows that are about to be rolled back.
            \App\Support\ChapterMasterCache::bump($tenant, (int) $target['standard_id'], (int) $target['subject_id']);

            return $result;
        } finally {
            $this->releaseLock($lock);
        }
    }

    private function assertOriginSchema(): void
    {
        foreach ([
            'topic_master' => ['textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'],
            'lms_concept' => ['textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'],
        ] as $table => $columns) {
            if (!Schema::hasTable($table) || array_filter($columns, fn ($column) => !Schema::hasColumn($table, $column)) !== []) {
                throw new TextbookStoreException('Textbook hierarchy storage is not ready. Apply the textbook item provenance database update before approving.', [], 503);
            }
        }
    }

    /**
     * Safely reclaims legacy rows only when the previous stored manifest names their ids and their extraction provenance
     * and exact name/page still identify one current item. Ambiguous or curriculum/AI rows remain untouched.
     *
     * @param array<string,mixed> $chapter
     * @param list<array<string,mixed>> $topicDesired
     * @param list<array<string,mixed>> $conceptDesired
     * @param array<string,mixed> $storedSummary
     * @return array{topics:array<string,int>,concepts:array<string,int>}
     */
    private function legacyAdoptions(int $tenant, int $documentId, string $chapterKey, array $topicDesired, array $conceptDesired, array $storedSummary): array
    {
        $empty = ['topics' => [], 'concepts' => [], 'hide_topics' => [], 'hide_concepts' => []];
        $extractionId = (int) ($storedSummary['chapters'][$chapterKey]['extraction_id'] ?? 0);
        $storedItems = (array) ($storedSummary['items'][$chapterKey] ?? []);
        if ($extractionId <= 0 || $storedItems === []) {
            return $empty;
        }

        $topicIds = array_values(array_filter(array_map(static fn ($item) => (int) ($item['id'] ?? 0), (array) ($storedItems['topics'] ?? []))));
        $topicRows = $topicIds === [] ? collect() : DB::table('topic_master')->whereIn('id', $topicIds)
            ->where('sub_institute_id', $tenant)->where('extraction_id', $extractionId)
            ->whereNull('textbook_document_id')->get(['id', 'name', 'main_topic_id', 'source_evidence']);
        $provenTopicRows = [];
        foreach ($topicRows as $row) {
            $page = $this->textbookEvidencePage($row->source_evidence);
            if ($page === null) {
                continue;
            }
            $provenTopicRows[(int) $row->id] = $row;
            $matches = array_values(array_filter($topicDesired, fn ($item) =>
                (string) $item['name'] === (string) $row->name
                && (int) $item['page'] === $page
                && (($item['parent_key'] === null) === ((int) $row->main_topic_id === 0))
            ));
            if (count($matches) === 1) {
                $empty['topics'][$matches[0]['key']] = (int) $row->id;
            }
        }

        $conceptIds = array_values(array_filter(array_map(static fn ($item) => (int) ($item['id'] ?? 0), (array) ($storedItems['concepts'] ?? []))));
        $conceptRows = $conceptIds === [] ? collect() : DB::table('lms_concept')->whereIn('id', $conceptIds)
            ->where('sub_institute_id', $tenant)->where('extraction_id', $extractionId)
            ->whereNull('textbook_document_id')->get(['id', 'name', 'source_evidence']);
        $provenConceptIds = [];
        foreach ($conceptRows as $row) {
            $page = $this->textbookEvidencePage($row->source_evidence);
            if ($page === null) {
                continue;
            }
            $provenConceptIds[] = (int) $row->id;
            $matches = array_values(array_filter($conceptDesired, fn ($item) =>
                (string) $item['name'] === (string) $row->name && (int) $item['page'] === $page
            ));
            if (count($matches) === 1) {
                $empty['concepts'][$matches[0]['key']] = (int) $row->id;
            } elseif ($matches === []) {
                $empty['hide_concepts'][] = (int) $row->id;
            }
        }
        foreach ($provenTopicRows as $id => $row) {
            if (in_array($id, $empty['topics'], true)) {
                continue;
            }
            $matches = array_filter($topicDesired, fn ($item) =>
                (string) $item['name'] === (string) $row->name
                && $this->textbookEvidencePage($row->source_evidence) === (int) $item['page']
                && (($item['parent_key'] === null) === ((int) $row->main_topic_id === 0))
            );
            if ($matches !== []) {
                continue;
            }
            $otherConcepts = DB::table('lms_concept')->where('topic_id', $id)
                ->where(fn ($query) => $query->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
                ->whereNotIn('id', $provenConceptIds)->exists();
            if (!$otherConcepts) {
                $empty['hide_topics'][] = (int) $id;
            }
        }

        return $empty;
    }

    private function textbookEvidencePage(?string $evidence): ?int
    {
        return preg_match('/^Textbook p\.(\d+)/', (string) $evidence, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * Compare approved items with rows owned by this exact textbook. Rows with no provenance are never claimed or modified.
     *
     * @param list<array<string,mixed>> $chapters
     * @return array<string,mixed>
     */
    private function previewPlan(int $tenant, int $documentId, array $target, array $chapters): array
    {
        $plan = ['chapters' => [], 'summary' => [
            'add_topics' => 0, 'update_topics' => 0, 'hide_topics' => 0,
            'add_concepts' => 0, 'update_concepts' => 0, 'hide_concepts' => 0,
            'adopt_topics' => 0, 'adopt_concepts' => 0,
            'unchanged_topics' => 0, 'unchanged_concepts' => 0,
        ], 'adoptions' => []];
        $record = DocumentPdfExtraction::where('document_id', $documentId)->where('pipeline', 'textbook')->orderByDesc('id')->first();
        $storedSummary = is_array($record?->textbook_summary) ? $record->textbook_summary['stored'] ?? [] : [];
        foreach ($chapters as $idx => $chapter) {
            $chapterOrder = (int) ($chapter['chapter_order'] ?? $idx);
            $unmapped = ($chapter['mapping']['chapter_id'] ?? null) === null;
            if (!empty($chapter['skip']) || !$this->hasApproved($chapter) || ($unmapped && !TextbookChapterOrigin::supported())) {
                continue;
            }
            $chapterId = (int) (($chapter['mapping']['chapter_id'] ?? null) ?? ($chapter['own_chapter_id'] ?? 0));
            $extScope = DocumentPdfExtraction::where('document_id', $documentId)->where('pipeline', 'textbook')->orderByDesc('id')->first(['parent_document_id', 'single_chapter_id']);
            $singleChapterId = (int) ($extScope?->single_chapter_id ?? 0);
            if ($singleChapterId > 0 && (int) ($extScope?->parent_document_id ?? 0) > 0 && $chapterId !== $singleChapterId) {
                throw new TextbookStoreException('This upload is scoped to a different curriculum chapter.', [(string) $chapter['key'] => ['Choose only the chapter selected when this PDF was uploaded.']], 409);
            }
            $chapterKey = (string) $chapter['key'];
            $oldTopics = DB::table('topic_master')->where('sub_institute_id', $tenant)
                ->where('textbook_document_id', $documentId)->where('textbook_chapter_key', $chapterKey)
                ->get(['id', 'chapter_id', 'name', 'main_topic_id', 'topic_show_hide', 'topic_sort_order', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'])
                ->keyBy('textbook_item_key');
            $oldConcepts = DB::table('lms_concept')->where('sub_institute_id', $tenant)
                ->where('textbook_document_id', $documentId)->where('textbook_chapter_key', $chapterKey)
                ->get(['id', 'chapter_id', 'name', 'description', 'definition', 'topic_id', 'concept_show_hide', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'])
                ->keyBy('textbook_item_key');

            // Reuse only exact textbook-owned rows already linked to this same curriculum chapter. Curriculum and
            // AI rows are never adopted by name; a reused row keeps its original source document untouched.
            $crossTopics = DB::table('topic_master')->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)
                ->where('textbook_document_id', '<>', $documentId)->where(fn ($q) => $q->whereNull('topic_show_hide')->orWhere('topic_show_hide', '<>', 0))
                ->get(['id', 'chapter_id', 'name', 'main_topic_id', 'topic_show_hide', 'topic_sort_order', 'textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'])
                ->groupBy(fn ($row) => mb_strtolower(trim((string) $row->name)));
            $crossConcepts = DB::table('lms_concept')->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)
                ->where('textbook_document_id', '<>', $documentId)->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
                ->get(['id', 'chapter_id', 'name', 'description', 'definition', 'topic_id', 'concept_show_hide', 'textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order'])
                ->groupBy(fn ($row) => mb_strtolower(trim((string) $row->name)));

            $baseOrder = $chapterId > 0
                ? (int) DB::table('topic_master')->where('chapter_id', $chapterId)
                    ->where(function ($q) use ($documentId) {
                        $q->whereNull('textbook_document_id')->orWhere('textbook_document_id', '<>', $documentId);
                    })->max('topic_sort_order')
                : 0;
            $topicDesired = [];
            $conceptDesired = [];
            $order = 0;
            foreach ($chapter['topics'] as $topic) {
                if (!$topic['included'] || !$topic['approved']) {
                    continue;
                }
                $topicDesired[] = [
                    'key' => (string) $topic['key'], 'name' => (string) $topic['name'], 'parent_key' => null,
                    'order' => $order, 'page' => (int) ($topic['page'] ?? 0), 'sort_order' => $baseOrder + (($chapterOrder + 1) * 10000) + $order,
                ];
                foreach ($topic['concepts'] as $conceptOrder => $concept) {
                    if ($concept['included'] && $concept['approved']) {
                        $conceptDesired[] = [
                            'key' => (string) $concept['key'],
                            'name' => (string) $concept['name'],
                            'description' => $concept['description'] ?? null,
                            'definition' => $concept['definition'] ?? null,
                            'parent_key' => (string) $topic['key'],
                            'order' => (int) $conceptOrder,
                            'page' => (int) ($concept['page'] ?? 0),
                        ];
                    }
                }
                $order++;
                foreach ($topic['subtopics'] as $subtopic) {
                    if (!$subtopic['included'] || !$subtopic['approved']) {
                        continue;
                    }
                    $topicDesired[] = [
                        'key' => (string) $subtopic['key'], 'name' => (string) $subtopic['name'], 'parent_key' => (string) $topic['key'],
                        'order' => $order, 'page' => (int) ($subtopic['page'] ?? 0), 'sort_order' => $baseOrder + (($chapterOrder + 1) * 10000) + $order,
                    ];
                    foreach ($subtopic['concepts'] as $conceptOrder => $concept) {
                        if ($concept['included'] && $concept['approved']) {
                            $conceptDesired[] = [
                                'key' => (string) $concept['key'],
                                'name' => (string) $concept['name'],
                                'description' => $concept['description'] ?? null,
                                'definition' => $concept['definition'] ?? null,
                                'parent_key' => (string) $subtopic['key'],
                                'order' => (int) $conceptOrder,
                                'page' => (int) ($concept['page'] ?? 0),
                            ];
                        }
                    }
                    $order++;
                }
            }

            $adoptions = $this->legacyAdoptions($tenant, $documentId, $chapterKey, $topicDesired, $conceptDesired, $storedSummary);
            $sharedTopics = [];
            $sharedConcepts = [];
            foreach ($adoptions['topics'] as $key => $id) {
                if (!isset($oldTopics[$key])) {
                    $legacy = DB::table('topic_master')->where('id', $id)->first();
                    if ($legacy) {
                        $oldTopics->put((string) $key, $legacy);
                    }
                }
            }
            foreach ($adoptions['concepts'] as $key => $id) {
                if (!isset($oldConcepts[$key])) {
                    $legacy = DB::table('lms_concept')->where('id', $id)->first();
                    if ($legacy) {
                        $oldConcepts->put((string) $key, $legacy);
                    }
                }
            }

            $topicIds = [];
            foreach ($topicDesired as $item) {
                $old = $oldTopics[$item['key']] ?? null;
                if ($old === null) {
                    $matches = $crossTopics[mb_strtolower(trim($item['name']))] ?? collect();
                    if ($item['parent_key'] !== null) {
                        $parentKey = $item['parent_key'];
                        $parentId = $topicIds[$parentKey] ?? (int) ($oldTopics[$parentKey]->id ?? 0);
                        $matches = $matches->where('main_topic_id', $parentId);
                    } else {
                        $matches = $matches->where('main_topic_id', 0);
                    }
                    if ($matches->count() === 1) {
                        $old = $matches->first();
                        $sharedTopics[$item['key']] = (int) $old->id;
                    }
                }
                $parentId = $item['parent_key'] === null ? 0 : (int) ($topicIds[$item['parent_key']] ?? ($oldTopics[$item['parent_key']]->id ?? 0));
                $same = $old !== null
                    && (int) $old->chapter_id === $chapterId
                    && (string) $old->name === $item['name']
                    && (int) $old->main_topic_id === $parentId
                    && (int) $old->topic_sort_order === $item['sort_order']
                    && (string) ($old->textbook_parent_key ?? '') === (string) ($item['parent_key'] ?? '')
                    && (int) $old->textbook_order === $item['order']
                    && (int) $old->topic_show_hide !== 0;
                $adopted = isset($adoptions['topics'][$item['key']]) || ($old !== null && (int) ($old->textbook_document_id ?? $documentId) !== $documentId);
                $action = $adopted ? 'adopt' : ($old === null ? 'add' : ($same ? 'unchanged' : 'update'));
                $id = $old !== null ? (int) $old->id : null;
                if ($id !== null) {
                    $topicIds[$item['key']] = $id;
                }
                $plan['summary'][($adopted ? 'adopt' : $action) . '_topics']++;
                $plan['chapters'][$chapterKey]['topics'][] = $item + ['id' => $id, 'action' => $action];
            }
            foreach ($oldTopics as $key => $old) {
                if (!isset($topicIds[(string) $key]) && (int) ($old->textbook_document_id ?? $documentId) === $documentId) {
                    $plan['summary']['hide_topics']++;
                    $plan['chapters'][$chapterKey]['topics'][] = [
                        'id' => (int) $old->id, 'key' => (string) $key, 'name' => (string) $old->name,
                        'parent_key' => $old->textbook_parent_key, 'order' => (int) $old->textbook_order, 'action' => 'hide',
                    ];
                }
            }

            foreach ($conceptDesired as $item) {
                $old = $oldConcepts[$item['key']] ?? null;
                $parentId = (int) ($topicIds[$item['parent_key']] ?? ($oldTopics[$item['parent_key']]->id ?? 0));
                if ($old === null) {
                    $matches = ($crossConcepts[mb_strtolower(trim($item['name']))] ?? collect())->where('topic_id', $parentId);
                    if ($matches->count() === 1) {
                        $old = $matches->first();
                        $sharedConcepts[$item['key']] = (int) $old->id;
                    }
                }
                $same = $old !== null
                    && (int) $old->chapter_id === $chapterId
                    && (string) $old->name === $item['name']
                    && (string) ($old->description ?? '') === (string) ($item['description'] ?? '')
                    && (string) ($old->definition ?? '') === (string) ($item['definition'] ?? '')
                    && (int) $old->topic_id === $parentId
                    && (string) ($old->textbook_parent_key ?? '') === $item['parent_key']
                    && (int) ($old->textbook_order ?? 0) === $item['order']
                    && (int) ($old->concept_show_hide ?? 1) !== 0;
                $adopted = isset($adoptions['concepts'][$item['key']]) || ($old !== null && (int) ($old->textbook_document_id ?? $documentId) !== $documentId);
                $action = $adopted ? 'adopt' : ($old === null ? 'add' : ($same ? 'unchanged' : 'update'));
                $id = $old !== null ? (int) $old->id : null;
                $plan['summary'][($adopted ? 'adopt' : $action) . '_concepts']++;
                $plan['chapters'][$chapterKey]['concepts'][] = $item + ['id' => $id, 'action' => $action];
            }
            foreach ($oldConcepts as $key => $old) {
                if (!in_array((string) $key, array_column($conceptDesired, 'key'), true) && (int) ($old->textbook_document_id ?? $documentId) === $documentId) {
                    $plan['summary']['hide_concepts']++;
                    $plan['chapters'][$chapterKey]['concepts'][] = [
                        'id' => (int) $old->id, 'key' => (string) $key, 'name' => (string) $old->name,
                        'parent_key' => $old->textbook_parent_key, 'order' => (int) $old->textbook_order, 'action' => 'hide',
                    ];
                }
            }
            foreach ($adoptions['hide_topics'] as $id) {
                $legacy = DB::table('topic_master')->where('id', $id)->first();
                if ($legacy) {
                    $plan['summary']['hide_topics']++;
                    $plan['chapters'][$chapterKey]['topics'][] = [
                        'id' => (int) $id, 'key' => 'legacy-' . $id, 'name' => (string) $legacy->name,
                        'parent_key' => null, 'order' => null, 'action' => 'hide',
                    ];
                }
            }
            foreach ($adoptions['hide_concepts'] as $id) {
                $legacy = DB::table('lms_concept')->where('id', $id)->first();
                if ($legacy) {
                    $plan['summary']['hide_concepts']++;
                    $plan['chapters'][$chapterKey]['concepts'][] = [
                        'id' => (int) $id, 'key' => 'legacy-' . $id, 'name' => (string) $legacy->name,
                        'parent_key' => null, 'order' => null, 'action' => 'hide',
                    ];
                }
            }
            $adoptions['shared_topics'] = $sharedTopics;
            $adoptions['shared_concepts'] = $sharedConcepts;
            $plan['adoptions'][$chapterKey] = $adoptions;
            $plan['chapters'][$chapterKey] += ['key' => $chapterKey, 'name' => (string) ($chapter['name'] ?? ''), 'chapter_id' => $chapterId];
        }
        $plan['chapters'] = array_values($plan['chapters']);
        $plan['fingerprint'] = hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $plan;
    }

    /** @return array<string,mixed> */
    private function run(DocumentMaster $doc, array $target, array $chapters, array $pageMarkdown, ?int $userId, array $adoptions): array
    {
        $tenant = (int) $doc->sub_institute_id;
        $summary = ['chapters' => [], 'created' => ['topics' => 0, 'subtopics' => 0, 'concepts' => 0], 'matched' => ['topics' => 0, 'subtopics' => 0, 'concepts' => 0], 'outcome_links' => 0, 'outcome_suggestions' => [], 'items' => []];
        $expected = [];

        foreach ($chapters as $idx => $ch) {
            $chapterOrder = (int) ($ch['chapter_order'] ?? $idx);
            // A chapter without a curriculum chapter is still stored, under its own textbook chapter row; it is mapped later.
            $unmapped = $ch['mapping']['chapter_id'] === null;
            if (!empty($ch['skip']) || ($unmapped && !TextbookChapterOrigin::supported())) {
                continue;
            }
            if (!$this->hasApproved($ch)) {
                $summary['chapters'][$ch['key']] = ['status' => 'nothing_approved', 'topics' => 0, 'subtopics' => 0, 'concepts' => 0];
                continue;
            }
            $prevChapterIds = DB::table('topic_master')->where('sub_institute_id', $tenant)
                ->where('textbook_document_id', (int) $doc->id)->where('textbook_chapter_key', (string) $ch['key'])
                ->pluck('chapter_id')
                ->merge(
                    DB::table('lms_concept')->where('sub_institute_id', $tenant)
                        ->where('textbook_document_id', (int) $doc->id)->where('textbook_chapter_key', (string) $ch['key'])
                        ->pluck('chapter_id')
                )
                ->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();

            if ($unmapped) {
                $chapterId = TextbookChapterOrigin::ensure($tenant, (int) $doc->id, $target, $ch, $userId);
            } else {
                $chapterId = (int) $ch['mapping']['chapter_id'];
                $row = DB::table('chapter_master')->where('id', $chapterId)->where('sub_institute_id', $tenant)
                    ->where('standard_id', $target['standard_id'])->where('subject_id', $target['subject_id'])->first();
                if (!$row) {
                    throw new TextbookStoreException('A mapped chapter does not belong to this school, standard and subject.', [$ch['key'] => ['The chosen curriculum chapter is not valid for this textbook.']]);
                }
            }

            $extractionId = $this->chapterExtraction($doc, $target, $ch, $chapterId, $pageMarkdown);
            if ($unmapped) {
                DB::table('chapter_master')->where('id', $chapterId)->whereNull('extraction_id')->update(['extraction_id' => $extractionId, 'updated_at' => now()]);
            }
            $res = $this->storeChapterExact($tenant, (int) $doc->id, $target, $ch, $chapterId, $extractionId, $userId, $chapterOrder, $adoptions[$ch['key']] ?? []);
            // Clean up stale links/intelligence if this chapter was re-mapped from a different chapter_id.
            $movedConceptIds = array_keys($res['concept_rows']);
            foreach ($prevChapterIds as $oldChapterId) {
                if ($oldChapterId === $chapterId) {
                    continue;
                }
                if ($movedConceptIds !== [] && Schema::hasTable('lms_concept_outcome')) {
                    DB::table('lms_concept_outcome')
                        ->whereIn('concept_id', $movedConceptIds)
                        ->where('chapter_id', $oldChapterId)
                        ->where('match_source', 'textbook_rule')
                        ->delete();
                }
                if ($movedConceptIds !== []) {
                    $this->intelligence->removeConceptsFromChapter($tenant, $oldChapterId, $movedConceptIds, (int) $doc->id);
                }
                if (!$unmapped && TextbookChapterOrigin::supported()) {
                    $isOwnOld = DB::table('chapter_master')->where('id', $oldChapterId)
                        ->where('sub_institute_id', $tenant)->where('source_type', TextbookChapterOrigin::TYPE)
                        ->where('source_document_id', (int) $doc->id)->exists();
                    if ($isOwnOld
                        && !DB::table('topic_master')->where('chapter_id', $oldChapterId)->exists()
                        && !DB::table('lms_concept')->where('chapter_id', $oldChapterId)->exists()) {
                        DB::table('chapter_master')->where('id', $oldChapterId)->delete();
                    }
                }
            }
            // Outcomes belong to curriculum chapters; an unmapped chapter has none to link until it is mapped.
            $res['outcome_links'] = $unmapped ? 0 : $this->linkOutcomes($target, $chapterId, $extractionId, $res['concept_rows'], (string) ($ch['name'] ?? ''), $summary['outcome_suggestions']);
            $summary['outcome_links'] += $res['outcome_links'];
            // Keep intelligence ownership with the source PDF when this upload reused existing textbook concepts.
            $sourceIds = array_values(array_unique(array_filter(array_map(static fn ($row) => (int) ($row['document_id'] ?? 0), $res['concept_rows']))));
            $intelDocumentId = count($sourceIds) === 1 ? $sourceIds[0] : (int) $doc->id;
            $res['intelligence'] = $this->intelligence->store($tenant, $target, $ch, $chapterId, $extractionId, $res['concept_rows'], $intelDocumentId);
            $summary['intelligence'][$ch['key']] = $res['intelligence'];
            foreach (['topics', 'subtopics', 'concepts'] as $k) {
                $summary['created'][$k] += $res['created'][$k];
                $summary['matched'][$k] += $res['matched'][$k];
            }
            $expected[$ch['key']] = ['chapter_id' => $chapterId, 'topics' => $res['topic_rows'], 'concepts' => $res['concept_rows']];
            $summary['chapters'][$ch['key']] = [
                'status' => 'stored', 'chapter_id' => $chapterId, 'extraction_id' => $extractionId, 'mapped' => !$unmapped,
                'topics' => count(array_filter($res['topic_rows'], fn ($t) => $t['main'] === 0)),
                'subtopics' => count(array_filter($res['topic_rows'], fn ($t) => $t['main'] !== 0)),
                'concepts' => count($res['concept_rows']),
                'created' => $res['created'], 'matched' => $res['matched'], 'outcome_links' => $res['outcome_links'],
                'intelligence' => $res['intelligence'],
            ];
            // 'text' is only needed for outcome matching; the summary keeps ids and pages.
            $summary['items'][$ch['key']] = [
                'topics' => array_values($res['topic_rows']),
                'concepts' => array_values(array_map(fn ($c) => array_diff_key($c, ['text' => 1, 'intel' => 1]), $res['concept_rows'])),
            ];
        }

        $this->readBack($tenant, $expected);

        return $summary;
    }

    /** @param array<string,mixed> $ch */
    private function hasApproved(array $ch): bool
    {
        foreach ($ch['topics'] as $t) {
            if ($t['included'] && $t['approved']) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- document_extractions

    /** @param array<string,mixed> $ch @param array<int,string> $pageMarkdown */
    private function chapterExtraction(DocumentMaster $doc, array $target, array $ch, int $chapterId, array $pageMarkdown): int
    {
        $tenant = (int) $doc->sub_institute_id;
        $md = '';
        for ($p = (int) $ch['pages']['from']; $p <= (int) $ch['pages']['to']; $p++) {
            if (isset($pageMarkdown[$p])) {
                $md .= $pageMarkdown[$p] . "\n\n";
            }
        }
        $sha = hash('sha256', $md !== '' ? $md : ('textbook:' . $doc->id . ':' . $ch['key']));
        $existing = DB::table('document_extractions')->where('document_type', 'Chapter')->where('sub_institute_id', $tenant)
            ->where('chapter_id', $chapterId)->where('content_sha256', $sha)->orderBy('id')->first(['id']);
        if ($existing) {
            return (int) $existing->id;
        }

        return $this->insert('document_extractions', [
            'document_type' => 'Chapter',
            'document_tittle' => mb_substr(trim(($doc->title ?: 'Textbook') . ' - ' . $ch['name']), 0, 190),
            'chapter_number' => preg_match('/\d{1,3}/', (string) ($ch['printed_number'] ?? ''), $m) ? (int) $m[0] : null,
            'standard' => preg_match('/\d{1,2}/', (string) ($target['standard_name'] ?? ''), $s) ? (int) $s[0] : null,
            'standard_id' => $target['standard_id'],
            'subject_name' => $target['subject_name'],
            'subject_id' => $target['subject_id'],
            'chapter_id' => $chapterId,
            'sub_institute_id' => $tenant,
            'syear' => $target['syear'],
            'pdf_url' => 'uploaded',
            'md_content' => $md,
            'page_count' => (int) $ch['pages']['count'],
            'image_extracted' => 0,
            'extraction_metadata' => json_encode([
                'source' => 'idms_textbook', 'document_id' => (int) $doc->id, 'file_name' => $doc->original_file_name,
                'pages' => ['from' => (int) $ch['pages']['from'], 'to' => (int) $ch['pages']['to']], 'textbook_chapter_key' => $ch['key'],
            ], JSON_UNESCAPED_UNICODE),
            'content_sha256' => $sha,
            'extraction_status' => 'extracted',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------- topics and concepts

    /**
     * Persist only by stable extraction item keys. Similar curriculum labels are separate records and cannot be reused.
     *
     * @param array<string,mixed> $ch
     * @return array{created:array<string,int>,matched:array<string,int>,topic_rows:array<int,array<string,mixed>>,concept_rows:array<int,array<string,mixed>>}
     */
    private function storeChapterExact(int $tenant, int $documentId, array $target, array $ch, int $chapterId, int $extractionId, ?int $userId, int $chapterOrder, array $adoptions): array
    {
        $chapterKey = (string) $ch['key'];
        $baseOrder = (int) DB::table('topic_master')->where('chapter_id', $chapterId)
            ->where(function ($q) use ($documentId) {
                $q->whereNull('textbook_document_id')->orWhere('textbook_document_id', '<>', $documentId);
            })->max('topic_sort_order');
        $topicOrigin = DB::table('topic_master')->where('sub_institute_id', $tenant)
            ->where('textbook_document_id', $documentId)->where('textbook_chapter_key', $chapterKey)
            // The store/read-back rows below need ownership, parent and order
            // metadata when an already stored textbook is approved again.
            ->get(['id', 'textbook_item_key', 'textbook_document_id', 'textbook_parent_key', 'textbook_order', 'textbook_chapter_key'])
            ->keyBy('textbook_item_key');
        $conceptOrigin = DB::table('lms_concept')->where('sub_institute_id', $tenant)
            ->where('textbook_document_id', $documentId)->where('textbook_chapter_key', $chapterKey)
            ->get(['id', 'textbook_item_key', 'textbook_document_id', 'textbook_parent_key', 'textbook_order', 'textbook_chapter_key'])
            ->keyBy('textbook_item_key');
        foreach ((array) ($adoptions['topics'] ?? []) as $key => $id) {
            $row = DB::table('topic_master')->where('id', $id)->where('sub_institute_id', $tenant)->first();
            if ($row) {
                $topicOrigin->put((string) $key, $row);
            }
        }
        foreach ((array) ($adoptions['shared_topics'] ?? []) as $key => $id) {
            $row = DB::table('topic_master')->where('id', $id)->where('sub_institute_id', $tenant)->first();
            if ($row) $topicOrigin->put((string) $key, $row);
        }
        foreach ((array) ($adoptions['concepts'] ?? []) as $key => $id) {
            $row = DB::table('lms_concept')->where('id', $id)->where('sub_institute_id', $tenant)->first();
            if ($row) {
                $conceptOrigin->put((string) $key, $row);
            }
        }
        foreach ((array) ($adoptions['shared_concepts'] ?? []) as $key => $id) {
            $row = DB::table('lms_concept')->where('id', $id)->where('sub_institute_id', $tenant)->first();
            if ($row) $conceptOrigin->put((string) $key, $row);
        }

        $created = ['topics' => 0, 'subtopics' => 0, 'concepts' => 0];
        $matched = ['topics' => 0, 'subtopics' => 0, 'concepts' => 0];
        $topicRows = [];
        $conceptRows = [];
        $usedTopics = [];
        $usedConcepts = [];
        $topicOrder = 0;

        $storeTopic = function (array $t, int $main, ?string $parentKey) use (&$topicOrder, $baseOrder, $chapterOrder, $topicOrigin, &$usedTopics, &$created, &$matched, &$topicRows, $tenant, $target, $chapterId, $extractionId, $documentId, $chapterKey, $userId): int {
            $key = (string) $t['key'];
            $order = $topicOrder++;
            $old = $topicOrigin[$key] ?? null;
            $shared = $old !== null && (int) ($old->textbook_document_id ?? 0) !== $documentId;
            $values = [
                'sub_institute_id' => $tenant,
                'chapter_id' => $chapterId,
                'extraction_id' => $extractionId,
                'main_topic_id' => $main,
                'name' => mb_substr(trim((string) $t['name']), 0, 245),
                'topic_show_hide' => 1,
                'topic_sort_order' => $baseOrder + (($chapterOrder + 1) * 10000) + $order,
                'syear' => $target['syear'],
                'source_evidence' => mb_substr('Textbook p.' . ($t['page'] ?? '?') . ($t['evidence'] ? ': ' . $t['evidence'] : ''), 0, 512),
                'evidence_verified' => 1,
                'confidence' => 0.9,
                'textbook_document_id' => $documentId,
                'textbook_chapter_key' => $chapterKey,
                'textbook_item_key' => $key,
                'textbook_parent_key' => $parentKey,
                'textbook_order' => $order,
                'updated_at' => now(),
            ];
            if ($shared) {
                $id = (int) $old->id;
                $matched[$main === 0 ? 'topics' : 'subtopics']++;
                $isNew = false;
            } elseif ($old !== null) {
                $id = (int) $old->id;
                DB::table('topic_master')->where('id', $id)->update($values);
                $matched[$main === 0 ? 'topics' : 'subtopics']++;
                $isNew = false;
            } else {
                $values['created_by'] = $userId;
                $values['created_at'] = now();
                $id = $this->insert('topic_master', $values);
                $created[$main === 0 ? 'topics' : 'subtopics']++;
                $isNew = true;
            }
            $usedTopics[$key] = $id;
            $topicRows[$id] = [
                'id' => $id, 'main' => $main, 'page' => $t['page'], 'new' => $isNew,
                'key' => $shared ? (string) ($old->textbook_item_key ?? $key) : $key,
                'parent_key' => $shared ? ($old->textbook_parent_key ?? null) : $parentKey,
                'order' => $shared ? (int) ($old->textbook_order ?? $order) : $order, 'name' => (string) $t['name'],
                'document_id' => $shared ? (int) ($old->textbook_document_id ?? $documentId) : $documentId,
                'chapter_key' => $shared ? (string) ($old->textbook_chapter_key ?? $chapterKey) : $chapterKey,
                'item_key' => $shared ? (string) ($old->textbook_item_key ?? $key) : $key,
            ];

            return $id;
        };
        $storeConcept = function (array $c, int $topicId, string $topicKey, string $topicName, int $order) use ($conceptOrigin, &$usedConcepts, &$created, &$matched, &$conceptRows, $tenant, $target, $chapterId, $extractionId, $documentId, $chapterKey, $ch): void {
            $key = (string) $c['key'];
            $old = $conceptOrigin[$key] ?? null;
            $shared = $old !== null && (int) ($old->textbook_document_id ?? 0) !== $documentId;
            $values = [
                'name' => mb_substr(trim((string) $c['name']), 0, 191),
                'description' => $c['description'],
                'definition' => $c['definition'],
                'subject_id' => $target['subject_id'],
                'standard_id' => $target['standard_id'],
                'chapter_id' => $chapterId,
                'topic_id' => $topicId,
                'sub_institute_id' => $tenant,
                'syear' => $target['syear'],
                'source_evidence' => mb_substr('Textbook p.' . ($c['page'] ?? '?') . ($c['evidence'] ? ': ' . $c['evidence'] : ''), 0, 512),
                'evidence_verified' => 1,
                'confidence' => round((float) $c['confidence'], 3),
                'concept_show_hide' => 1,
                'textbook_document_id' => $documentId,
                'textbook_chapter_key' => $chapterKey,
                'textbook_item_key' => $key,
                'textbook_parent_key' => $topicKey,
                'textbook_order' => $order,
                'updated_at' => now(),
            ];
            if ($shared) {
                $id = (int) $old->id;
                $matched['concepts']++;
                $isNew = false;
            } elseif ($old !== null) {
                $id = (int) $old->id;
                DB::table('lms_concept')->where('id', $id)->update($values);
                $matched['concepts']++;
                $isNew = false;
            } else {
                $values['extraction_id'] = $extractionId;
                $values['review_status'] = 'verified';
                $values['created_at'] = now();
                $id = $this->insert('lms_concept', $values);
                $created['concepts']++;
                $isNew = true;
            }
            $usedConcepts[$key] = $id;
            $conceptRows[$id] = [
                'id' => $id, 'topic' => $topicId, 'page' => $c['page'], 'pages' => $c['pages'], 'new' => $isNew,
                'text' => $this->conceptText($c), 'intel' => $c['intelligence'] ?? null, 'printed_pages' => $c['printed_pages'] ?? null,
                'edits_hash' => !empty($c['intelligence_edits']) ? sha1(json_encode($c['intelligence_edits'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) : null,
                'name' => (string) $c['name'], 'ctx' => $topicName . ' ' . ($ch['name'] ?? ''), 'topic_name' => $topicName, 'key' => $key,
                'topic_key' => $shared ? (string) ($old->textbook_parent_key ?? $topicKey) : $topicKey,
                'order' => $shared ? (int) ($old->textbook_order ?? $order) : $order,
                'document_id' => $shared ? (int) ($old->textbook_document_id ?? $documentId) : $documentId,
                'chapter_key' => $shared ? (string) ($old->textbook_chapter_key ?? $chapterKey) : $chapterKey,
                'item_key' => $shared ? (string) ($old->textbook_item_key ?? $key) : $key,
            ];
        };

        foreach ($ch['topics'] as $t) {
            if (!$t['included'] || !$t['approved']) {
                continue;
            }
            $topicId = $storeTopic($t, 0, null);
            foreach ($t['concepts'] as $conceptOrder => $c) {
                if ($c['included'] && $c['approved']) {
                    $storeConcept($c, $topicId, (string) $t['key'], (string) $t['name'], (int) $conceptOrder);
                }
            }
            foreach ($t['subtopics'] as $s) {
                if (!$s['included'] || !$s['approved']) {
                    continue;
                }
                $subId = $storeTopic($s, $topicId, (string) $t['key']);
                foreach ($s['concepts'] as $conceptOrder => $c) {
                    if ($c['included'] && $c['approved']) {
                        $storeConcept($c, $subId, (string) $s['key'], (string) $t['name'] . ' ' . (string) $s['name'], (int) $conceptOrder);
                    }
                }
            }
        }

        foreach ($topicOrigin as $key => $old) {
            if (!isset($usedTopics[(string) $key])) {
                DB::table('topic_master')->where('id', $old->id)->update(['topic_show_hide' => 0, 'updated_at' => now()]);
            }
        }
        foreach ($conceptOrigin as $key => $old) {
            if (!isset($usedConcepts[(string) $key])) {
                DB::table('lms_concept')->where('id', $old->id)->update(['concept_show_hide' => 0]);
            }
        }
        foreach ((array) ($adoptions['hide_topics'] ?? []) as $id) {
            DB::table('topic_master')->where('id', $id)->where('sub_institute_id', $tenant)
                ->whereNull('textbook_document_id')->update(['topic_show_hide' => 0, 'updated_at' => now()]);
        }
        foreach ((array) ($adoptions['hide_concepts'] ?? []) as $id) {
            DB::table('lms_concept')->where('id', $id)->where('sub_institute_id', $tenant)
                ->whereNull('textbook_document_id')->update(['concept_show_hide' => 0]);
        }

        return ['created' => $created, 'matched' => $matched, 'topic_rows' => $topicRows, 'concept_rows' => $conceptRows];
    }

    /** @param array<string,mixed> $c */
    private function conceptText(array $c): string
    {
        return trim(($c['name'] ?? '') . ' ' . ($c['definition'] ?? '') . ' ' . ($c['description'] ?? ''));
    }

    // ---------------------------------------------------------------- learning outcomes and competencies

    /**
     * Links stored concepts to the curriculum's learning outcomes and competencies for this chapter. Only a match the
     * mapper rates as strong is written to lms_concept_outcome; a plausible but weaker one is returned in
     * $suggestions so the reviewer can decide, and nothing is written for it.
     *
     * @param array<int,array<string,mixed>> $conceptRows
     * @param list<array<string,mixed>> $suggestions
     */
    private function linkOutcomes(array $target, int $chapterId, int $extractionId, array $conceptRows, string $chapterName, array &$suggestions): int
    {
        if ($conceptRows === [] || empty($target['curriculum_id']) || !Schema::hasTable('lms_concept_outcome') || !Schema::hasTable('lms_learning_outcomes')) {
            return 0;
        }
        $curriculumId = (int) $target['curriculum_id'];
        $all = DB::table('lms_learning_outcomes')->where('curriculum_id', $curriculumId)->get(['id', 'code', 'type', 'description', 'parent_id', 'chapter_id']);
        $byId = $all->keyBy('id');
        $rows = [];
        foreach ($all as $o) {
            if ((int) $o->chapter_id !== $chapterId || !in_array($o->type, ['learning_outcome', 'competency'], true)) {
                continue;
            }
            $parent = $o->parent_id ? ($byId[$o->parent_id] ?? null) : null;
            $grand = $parent && $parent->parent_id ? ($byId[$parent->parent_id] ?? null) : null;
            $rows[] = [
                'id' => (int) $o->id, 'code' => (string) $o->code, 'type' => (string) $o->type, 'description' => (string) $o->description,
                'competency_code' => $o->type === 'learning_outcome' ? ($parent && $parent->type === 'competency' ? (string) $parent->code : null) : null,
                'goal_code' => $o->type === 'competency' ? ($parent && $parent->type === 'goal' ? (string) $parent->code : null) : ($grand && $grand->type === 'goal' ? (string) $grand->code : null),
            ];
        }
        $mapper = new TextbookOutcomeMapper($rows, $all->pluck('description')->map(fn ($d) => (string) $d)->all());
        if (!$mapper->hasOutcomes()) {
            return 0;
        }
        $byCode = [];
        foreach ($rows as $r) {
            $byCode[$r['id']] = $r;
        }

        $cols = $this->cols('lms_concept_outcome');
        $links = 0;
        foreach ($conceptRows as $row) {
            $res = $mapper->map((string) ($row['name'] ?? ''), (string) $row['text'], (string) ($row['ctx'] ?? '') . ' ' . $chapterName);
            if ($res['status'] === 'none' || $res['outcome'] === null) {
                continue;
            }
            $o = $res['outcome'];
            if ($res['status'] === 'suggested') {
                if (count($suggestions) < 300) {
                    $suggestions[] = ['concept_id' => (int) $row['id'], 'concept' => (string) ($row['name'] ?? ''), 'chapter_id' => $chapterId, 'outcome_code' => $o['code'], 'outcome_type' => $o['type'], 'score' => $res['score']];
                }
                continue;
            }
            if (DB::table('lms_concept_outcome')->where('concept_id', $row['id'])->where('outcome_code', $o['code'])->exists()) {
                continue;
            }
            $data = [
                'concept_id' => $row['id'], 'outcome_id' => (int) $o['id'], 'outcome_type' => $o['type'], 'outcome_code' => $o['code'],
                'curriculum_id' => $curriculumId, 'extraction_id' => $extractionId, 'chapter_id' => $chapterId,
                'match_source' => 'textbook_rule', 'match_score' => round($res['score'], 3),
                'competency_code' => $o['competency_code'] ?? null, 'goal_code' => $o['goal_code'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table('lms_concept_outcome')->insert(array_intersect_key($data, array_flip($cols)));
            $links++;
        }
        unset($byCode);

        return $links;
    }

    // ---------------------------------------------------------------- verification

    /** @param array<string,array{chapter_id:int,topics:array<int,array<string,mixed>>,concepts:array<int,array<string,mixed>>}> $expected */
    private function readBack(int $tenant, array $expected): void
    {
        foreach ($expected as $key => $e) {
            $topicIds = array_keys($e['topics']);
            $conceptIds = array_keys($e['concepts']);
            $okTopics = $topicIds === [] ? 0 : DB::table('topic_master')->whereIn('id', $topicIds)->where('chapter_id', $e['chapter_id'])->where('sub_institute_id', $tenant)->count();
            $okConcepts = $conceptIds === [] ? 0 : DB::table('lms_concept')->whereIn('id', $conceptIds)->where('chapter_id', $e['chapter_id'])->where('sub_institute_id', $tenant)->count();
            if ($okTopics !== count($topicIds) || $okConcepts !== count($conceptIds)) {
                throw new TextbookStoreException('Storing could not be verified for a chapter, so nothing was saved.', [$key => ['The saved records could not be read back.']], 500);
            }
            foreach ($e['topics'] as $id => $expectedTopic) {
                $row = DB::table('topic_master')->where('id', $id)->first(['chapter_id', 'main_topic_id', 'name', 'textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order']);
                if (!$row
                    || (int) $row->chapter_id !== $e['chapter_id']
                    || (int) $row->main_topic_id !== (int) $expectedTopic['main']
                    || (string) $row->name !== (string) $expectedTopic['name']
                    || (int) $row->textbook_document_id !== (int) ($expectedTopic['document_id'] ?? 0)
                    || (string) $row->textbook_chapter_key !== (string) ($expectedTopic['chapter_key'] ?? '')
                    || (string) $row->textbook_item_key !== (string) ($expectedTopic['item_key'] ?? $expectedTopic['key'] ?? '')
                    || (string) ($row->textbook_parent_key ?? '') !== (string) ($expectedTopic['parent_key'] ?? '')
                    || (int) $row->textbook_order !== (int) $expectedTopic['order']) {
                    throw new TextbookStoreException('A saved textbook topic did not retain its approved hierarchy or order.', [$key => ['The saved topic tree differs from the reviewed proposal.']], 500);
                }
            }
            foreach ($e['concepts'] as $id => $expectedConcept) {
                $row = DB::table('lms_concept')->where('id', $id)->first(['chapter_id', 'topic_id', 'name', 'textbook_document_id', 'textbook_chapter_key', 'textbook_item_key', 'textbook_parent_key', 'textbook_order']);
                if (!$row
                    || (int) $row->chapter_id !== $e['chapter_id']
                    || (int) $row->topic_id !== (int) $expectedConcept['topic']
                    || (string) $row->name !== (string) $expectedConcept['name']
                    || (int) $row->textbook_document_id !== (int) ($expectedConcept['document_id'] ?? 0)
                    || (string) $row->textbook_chapter_key !== (string) ($expectedConcept['chapter_key'] ?? '')
                    || (string) $row->textbook_item_key !== (string) ($expectedConcept['item_key'] ?? $expectedConcept['key'] ?? '')
                    || (string) ($row->textbook_parent_key ?? '') !== (string) ($expectedConcept['topic_key'] ?? '')
                    || (int) $row->textbook_order !== (int) $expectedConcept['order']) {
                    throw new TextbookStoreException('A saved textbook concept did not retain its approved hierarchy or order.', [$key => ['The saved concept tree differs from the reviewed proposal.']], 500);
                }
            }
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string,mixed> $data */
    private function insert(string $table, array $data): int
    {
        return (int) DB::table($table)->insertGetId(array_intersect_key($data, array_flip($this->cols($table))));
    }

    /** @return list<string> */
    private function cols(string $table): array
    {
        return $this->columns[$table] ??= Schema::getColumnListing($table);
    }

    private function acquireLock(string $key): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        $got = DB::selectOne('select get_lock(?, 20) as l', [substr(sha1($key), 0, 32)]);
        if (!$got || (int) $got->l !== 1) {
            throw new TextbookStoreException('Another textbook is being stored for this standard and subject; try again in a minute.', [], 409);
        }
    }

    private function releaseLock(string $key): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }
        try {
            DB::select('select release_lock(?)', [substr(sha1($key), 0, 32)]);
        } catch (Throwable) {
        }
    }
}
