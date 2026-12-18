<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fills the review payload with Concept Intelligence for every concept (preview, nothing stored) and, when the textbook
 * is approved, writes the populated sections into the existing Concept Intelligence store.
 *
 * The existing store is `semantic_intelligence`: one row per chapter whose `full_intelegance_json.concepts[]` the
 * Teach/Learn concept screen reads (matched there by concept name, here also by `concept.concept_id`). No table, API or
 * screen is added. Chapter-level columns (knowledge, ability, ...) are left alone on purpose: the screen falls back to
 * them for a concept with no entry, so putting one concept's items there would show them under every other concept.
 */
final class TextbookIntelligenceService
{
    public function __construct(
        private readonly TextbookConceptIntelligence $rules = new TextbookConceptIntelligence(),
        private readonly TextbookContextDerivation $ctxd = new TextbookContextDerivation(),
    ) {
    }

    // ---------------------------------------------------------------- preview

    /**
     * @param list<array<string,mixed>> $chapters review chapters
     * @param array<string,mixed> $target
     * @return list<array<string,mixed>> the same chapters, each concept with `intelligence`, each chapter with `intelligence_coverage`
     */
    public function attach(array $chapters, array $target): array
    {
        $curriculum = $this->loadCurriculum($target);
        $bookConcepts = []; // concepts of the chapters before this one: a prerequisite may sit in an earlier chapter
        foreach ($chapters as &$ch) {
            if (!empty($ch['skip'])) {
                continue;
            }
            $chapterName = (string) ($ch['name'] ?? '');
            $chapterId = $ch['mapping']['chapter_id'] ?? null;
            $reason = null;
            $mapper = null;
            $competencies = [];
            $chapterRows = [];
            $goals = [];
            if ($chapterId === null) {
                $reason = 'This chapter is not mapped to a curriculum chapter yet, so outcomes and competencies cannot be linked.';
            } elseif ($curriculum === null) {
                $reason = 'The curriculum has no stored learning outcomes or competencies to map against.';
            } else {
                [$mapper, $competencies, $chapterRows, $goals] = $this->mapperFor($curriculum, (int) $chapterId);
                if ($mapper === null) {
                    $reason = 'The curriculum has no learning outcomes or competencies for this chapter.';
                }
            }

            // The whole chapter as context: every concept (with its text, kind and pages), every topic, and one sentence index.
            $siblings = [];
            $flat = [];
            $topics = [];
            $topicTexts = [];
            foreach ($ch['topics'] as $t) {
                $topics[] = ['name' => (string) $t['name'], 'pos' => count($flat)];
                if (!empty($t['content'])) {
                    $topicTexts[(string) $t['name']] = (string) $t['content'];
                }
                foreach ($this->conceptsOf($t) as $c) {
                    $siblings[] = ['name' => (string) $c['name'], 'topic' => (string) $t['name']];
                    $flat[] = ['name' => (string) $c['name'], 'topic' => (string) $t['name'], 'kind' => (string) ($c['kind'] ?? ''),
                        'content' => mb_substr((string) ($c['content'] ?? $c['description'] ?? ''), 0, 1500), 'pages' => array_values((array) ($c['pages'] ?? [])),
                        'printed_pages' => isset($c['printed_pages']) && is_array($c['printed_pages']) ? array_values($c['printed_pages']) : null];
                }
            }
            // Why the chapter is unmapped is the mapping's own reason, so the outcome sections say the real cause.
            if ($reason !== null && !empty($ch['mapping']['reason'])) {
                $reason .= ' ' . $ch['mapping']['reason'];
            }
            $headers = $this->ctxd->runningHeaders($flat);
            $clean = [];
            foreach ($flat as $i => $f) {
                $clean[$i] = $this->ctxd->stripHeaders($f['content'], $headers);
                $flat[$i]['content'] = $clean[$i];
            }
            $chapterCtx = ['clean' => $clean, 'df' => $this->ctxd->documentFrequency($flat), 'concepts' => $flat, 'topics' => $topics, 'index' => $this->ctxd->indexChapter($flat, $topicTexts), 'existing' => $this->existingFor($chapterId !== null ? (int) $chapterId : null),
                'book_concepts' => $bookConcepts, 'chapter_curriculum' => $chapterRows === [] ? null : ['rows' => $chapterRows, 'goals' => $goals, 'chapter' => (string) ($ch['mapping']['chapter_name'] ?? '')]];
            $pos = 0;
            foreach ($ch['topics'] as &$t) {
                $prev = null;
                $t['concepts'] = $this->attachTo($t['concepts'], $t, $chapterName, $siblings, $mapper, $competencies, $reason, $prev, $chapterCtx, $pos);
                foreach ($t['subtopics'] as &$s) {
                    $s['concepts'] = $this->attachTo($s['concepts'], $s, $chapterName, $siblings, $mapper, $competencies, $reason, $prev, $chapterCtx, $pos, (string) $t['name']);
                }
                unset($s);
            }
            unset($t);
            $ch['intelligence_coverage'] = $this->coverage($ch);
            foreach ($flat as $f) {
                $bookConcepts[] = ['name' => $f['name'], 'chapter' => $chapterName, 'pages' => $f['pages']];
            }
            $bookConcepts = array_slice($bookConcepts, -400);
        }
        unset($ch);

        return $chapters;
    }

    /**
     * @param list<array<string,mixed>> $concepts
     * @param array<string,mixed> $topic
     * @param list<array<string,string>> $siblings
     * @param array<string,string> $competencies
     * @return list<array<string,mixed>>
     */
    private function attachTo(array $concepts, array $topic, string $chapterName, array $siblings, ?TextbookOutcomeMapper $mapper, array $competencies, ?string $reason, ?string &$prev, array $chapterCtx = [], int &$pos = 0, ?string $parentTopic = null): array
    {
        $out = [];
        foreach ($concepts as $c) {
            $name = (string) $c['name'];
            $outcome = null;
            if ($mapper !== null) {
                // The same inputs the storing step uses, so the preview shows exactly what would be linked.
                $text = trim($name . ' ' . ($c['definition'] ?? '') . ' ' . ($c['description'] ?? ''));
                $outcome = $mapper->map($name, $text, (string) $topic['name'] . ' ' . $chapterName . ' ' . $chapterName);
            }
            // The text without the running page header the reader folded into it.
            $clean = $c;
            if (isset($chapterCtx['clean'][$pos])) {
                $clean['content'] = $chapterCtx['clean'][$pos];
                $clean['description'] = $chapterCtx['clean'][$pos];
            }
            $c['intelligence'] = $this->rules->build($clean, [
                'chapter' => $chapterName, 'topic' => $parentTopic ?? (string) $topic['name'], 'siblings' => $siblings, 'previous' => $prev,
                'outcome' => $outcome, 'competencies' => $competencies, 'curriculum_reason' => $reason,
                'pos' => $pos, 'kind' => (string) ($c['kind'] ?? ''), 'concepts' => $chapterCtx['concepts'] ?? [], 'topics' => $chapterCtx['topics'] ?? [], 'index' => $chapterCtx['index'] ?? [],
                'existing' => ($chapterCtx['existing'] ?? [])[P::key($name)] ?? null,
                'book_concepts' => $chapterCtx['book_concepts'] ?? [], 'chapter_curriculum' => $chapterCtx['chapter_curriculum'] ?? null, 'df' => $chapterCtx['df'] ?? [],
            ]);
            $this->validateSections($c);
            if (!empty($c['intelligence_edits'])) {
                $c['intelligence'] = $this->rules->applyDecisions($c['intelligence'], $c['intelligence_edits']);
            }
            unset($c['intelligence_edits']);
            $pos++;
            $prev = $name;
            $out[] = $c;
        }

        return $out;
    }

    /** @param array<string,mixed> $concept */
    private function validateSections(array $concept): void
    {
        $sections = (array) ($concept['intelligence']['sections'] ?? []);
        foreach (TextbookConceptIntelligence::SECTIONS as $key => $_label) {
            $section = $sections[$key] ?? null;
            $itemCount = is_array($section['items'] ?? null) ? count($section['items']) : 0;
            if (!is_array($section) || !array_key_exists('status', $section) || !is_array($section['items'] ?? null)
                || !array_key_exists('count', $section) || (int) $section['count'] !== $itemCount) {
                throw new TextbookStoreException('Concept Intelligence validation failed.', [(string) $concept['key'] => ['Section "' . $key . '" is missing or its count is invalid.']], 422);
            }
            if ((int) $section['count'] === 0 && trim((string) ($section['reason'] ?? '')) === '') {
                throw new TextbookStoreException('Concept Intelligence validation failed.', [(string) $concept['key'] => ['Section "' . $key . '" is empty without an explanation.']], 422);
            }
            foreach ($section['items'] as $item) {
                if (!is_array($item) || count(array_filter($item, static fn ($value) => is_string($value) ? trim($value) !== '' : $value !== null && $value !== [])) === 0) {
                    throw new TextbookStoreException('Concept Intelligence validation failed.', [(string) $concept['key'] => ['Section "' . $key . '" contains empty content.']], 422);
                }
            }
        }
    }

    /**
     * Concept entries the existing generator already stored for this chapter (not the ones this textbook wrote), by name.
     *
     * @return array<string,array<string,mixed>>
     */
    private function existingFor(?int $chapterId): array
    {
        if ($chapterId === null || !Schema::hasTable('semantic_intelligence')) {
            return [];
        }
        $out = [];
        foreach (DB::table('semantic_intelligence')->where('chapter_id', $chapterId)->orderBy('id')->limit(3)->pluck('full_intelegance_json') as $json) {
            $blob = is_string($json) ? json_decode($json, true) : null;
            foreach ((array) ($blob['concepts'] ?? []) as $e) {
                if (is_array($e) && empty($e['textbook_source']) && !empty($e['concept']['concept_name'])) {
                    $out[P::key((string) $e['concept']['concept_name'])] ??= $e;
                }
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $topic @return list<array<string,mixed>> */
    private function conceptsOf(array $topic): array
    {
        $all = $topic['concepts'] ?? [];
        foreach ($topic['subtopics'] ?? [] as $s) {
            $all = array_merge($all, $s['concepts'] ?? []);
        }

        return array_values($all);
    }

    /**
     * Section by section: how many of the chapter's concepts have it filled, pending, or only suggested.
     *
     * @param array<string,mixed> $ch
     * @return array<string,mixed>
     */
    public function coverage(array $ch): array
    {
        $sections = [];
        foreach (TextbookConceptIntelligence::SECTIONS as $k => $label) {
            $sections[$k] = ['label' => $label, 'populated' => 0, 'needs_review' => 0, 'pending' => 0, 'items' => 0, 'reasons' => []];
        }
        $n = 0;
        foreach ($ch['topics'] as $t) {
            foreach ($this->conceptsOf($t) as $c) {
                if (!isset($c['intelligence'])) {
                    continue;
                }
                $n++;
                foreach ($c['intelligence']['sections'] as $k => $s) {
                    if ($s['count'] > 0 && empty($s['needs_review'])) {
                        $sections[$k]['populated']++;
                        $sections[$k]['items'] += $s['count'];
                    } elseif ($s['count'] > 0) {
                        $sections[$k]['needs_review']++;
                    } else {
                        $sections[$k]['pending']++;
                        $r = (string) $s['reason'];
                        $sections[$k]['reasons'][$r] = ($sections[$k]['reasons'][$r] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($sections as &$s) {
            arsort($s['reasons']);
            $s['reasons'] = array_map(fn ($r, $c) => ['reason' => $r, 'concepts' => $c], array_keys($s['reasons']), array_values($s['reasons']));
        }
        unset($s);

        return ['concepts' => $n, 'sections' => $sections];
    }

    /** @return array{rows:\Illuminate\Support\Collection,corpus:list<string>,id:int}|null */
    private function loadCurriculum(array $target): ?array
    {
        $id = (int) ($target['curriculum_id'] ?? 0);
        if ($id === 0 || !Schema::hasTable('lms_learning_outcomes')) {
            return null;
        }
        $all = DB::table('lms_learning_outcomes')->where('curriculum_id', $id)->get(['id', 'code', 'type', 'description', 'parent_id', 'chapter_id']);
        if ($all->isEmpty()) {
            return null;
        }

        return ['rows' => $all, 'corpus' => $all->pluck('description')->map(fn ($d) => (string) $d)->all(), 'id' => $id];
    }

    /**
     * Same outcome rows and mapper as TextbookPersistenceService::linkOutcomes, so a preview matches what is stored.
     *
     * @param array{rows:\Illuminate\Support\Collection,corpus:list<string>,id:int} $cur
     * @return array{0:?TextbookOutcomeMapper,1:array<string,string>,2:list<array<string,mixed>>,3:array<string,string>} mapper, competencies by code, this chapter's rows, goals by code
     */
    private function mapperFor(array $cur, int $chapterId): array
    {
        $byId = $cur['rows']->keyBy('id');
        $rows = [];
        $competencies = [];
        $goals = [];
        foreach ($cur['rows'] as $o) {
            if ($o->type === 'goal') {
                $goals[(string) $o->code] = (string) $o->description;
            }
            if ($o->type === 'competency') {
                $competencies[(string) $o->code] = (string) $o->description;
            }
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
        $mapper = new TextbookOutcomeMapper($rows, $cur['corpus']);

        return [$mapper->hasOutcomes() ? $mapper : null, $competencies, $rows, $goals];
    }

    // ---------------------------------------------------------------- storing

    /**
     * Writes the populated, reviewed-clean sections of each stored concept into the chapter's semantic_intelligence row.
     * Idempotent: an entry is found by concept id (or by name when it has no id), and a section is replaced only if this
     * textbook wrote it before or it is empty, so a section filled by the existing generator is never overwritten.
     *
     * @param array<int,array<string,mixed>> $conceptRows stored concept rows (id, name, intel)
     * @return array{status:string,concepts:int,sections:int,created_row:bool,skipped_sections:int,reason?:string}
     */
    public function store(int $tenant, array $target, array $ch, int $chapterId, int $extractionId, array $conceptRows, int $documentId): array
    {
        $none = ['status' => 'skipped', 'concepts' => 0, 'sections' => 0, 'created_row' => false, 'skipped_sections' => 0];
        if (!Schema::hasTable('semantic_intelligence')) {
            return ['reason' => 'The semantic_intelligence table does not exist on this database.'] + $none;
        }
        $with = array_filter($conceptRows, fn ($r) => !empty($r['intel']['sections']));
        if ($with === []) {
            return ['reason' => 'No concept carried intelligence.'] + $none;
        }

        $row = DB::table('semantic_intelligence')->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)->orderBy('id')->lockForUpdate()->first();
        $blob = [];
        if ($row && is_string($row->full_intelegance_json ?? null) && $row->full_intelegance_json !== '') {
            $decoded = json_decode($row->full_intelegance_json, true);
            $blob = is_array($decoded) ? $decoded : [];
        }
        $entries = array_values(array_filter((array) ($blob['concepts'] ?? []), 'is_array'));

        $written = 0;
        $sections = 0;
        $skipped = 0;
        foreach ($with as $r) {
            $id = (int) $r['id'];
            $at = null;
            foreach ($entries as $i => $e) {
                $eid = (int) ($e['concept']['concept_id'] ?? 0);
                if ($eid === $id || ($eid === 0 && P::key((string) ($e['concept']['concept_name'] ?? '')) === P::key((string) $r['name']))) {
                    $at = $i;
                    break;
                }
            }
            $entry = $at !== null ? $entries[$at] : [];
            // Keep what the generator may have stored on the concept (type, difficulty, ...).
            $topicId = (int) ($r['topic'] ?? 0);
            $topicName = trim((string) ($r['topic_name'] ?? ''));
            $conceptMeta = [
                'concept_id' => $id,
                'concept_name' => (string) $r['name'],
                ...($topicId > 0 ? ['topic_id' => $topicId] : []),
                ...($topicName !== '' ? ['topic_name' => $topicName] : []),
            ];
            $entry['concept'] = array_merge((array) ($entry['concept'] ?? []), $conceptMeta);
            $prevKeys = (array) ($entry['textbook_source']['keys'] ?? []);
            $keys = [];
            $clearedKeys = [];
            $meta = [];
            foreach ($r['intel']['sections'] as $k => $s) {
                $blobKey = TextbookConceptIntelligence::BLOB_KEY[$k] ?? null;
                if ($blobKey === null || ($s['status'] ?? '') === 'existing_system') {
                    continue;
                }
                if (($s['count'] ?? 0) < 1) {
                    if (in_array($blobKey, $prevKeys, true) && $k !== 'overview') {
                        unset($entry[$blobKey]);
                        $clearedKeys[] = $blobKey;
                    }
                    continue;
                }
                // Persist every populated section visible in the approved concept coverage (including derived/to-confirm items);
                // drop only explicitly rejected items and strip internal UI review flags before writing to the table.
                $s['items'] = array_values(array_map(static function ($i) {
                    unset($i['review'], $i['rejected'], $i['decision'], $i['ref'], $i['edited']);

                    return $i;
                }, array_filter((array) ($s['items'] ?? []), static fn ($i) => empty($i['rejected']))));
                if ($s['items'] === []) {
                    if (in_array($blobKey, $prevKeys, true) && $k !== 'overview') {
                        unset($entry[$blobKey]);
                        $clearedKeys[] = $blobKey;
                    }
                    continue;
                }
                $s['count'] = count($s['items']);
                if ($k === 'overview') {
                    // The screen's Overview reads concept.definition ("What it means"), so that is where the overview goes.
                    $item = $s['items'][0];
                    if (!empty($entry['concept']['definition']) && !in_array($blobKey, $prevKeys, true)) {
                        $skipped++;
                        continue;
                    }
                    $entry['concept']['definition'] = (string) ($item['definition'] ?? $item['summary']);
                    $entry['concept']['summary'] = (string) $item['summary'];
                    $keys[] = $blobKey;
                    $meta[$k] = ['status' => $s['status'], 'source' => $s['source'], 'count' => $s['count']];
                    $sections++;
                    continue;
                }
                $existing = $entry[$blobKey] ?? null;
                if (!empty($existing) && !in_array($blobKey, $prevKeys, true)) {
                    $skipped++; // an earlier generator filled this one; leave it
                    continue;
                }
                if ($k === 'reasoning') {
                    // The screen reads agent_reasoning as {cognitive, pedagogy, assessment, rubrics}: one text per area.
                    $obj = [];
                    foreach ($s['items'] as $i) {
                        $obj[(string) $i['area']] = trim(($obj[(string) $i['area']] ?? '') . ' ' . (string) $i['text']);
                    }
                    $entry[$blobKey] = $obj; // every text opens with the rule-trace marker; no AI produced it
                } elseif ($k === 'rubrics') {
                    // The screen reads assessment_rubrics as {items: [...]}, one rubric per question.
                    $entry[$blobKey] = ['items' => $s['items']];
                } else {
                    $entry[$blobKey] = $s['items'];
                }
                $keys[] = $blobKey;
                $meta[$k] = ['status' => $s['status'], 'source' => $s['source'], 'count' => $s['count']];
                $sections++;
            }
            if ($keys === [] && $clearedKeys === []) {
                continue;
            }
            $entry['textbook_source'] = [
                'document_id' => $documentId, 'extraction_id' => $extractionId, 'method' => 'textbook-intelligence-v2',
                'pages' => array_values((array) ($r['pages'] ?? [])), 'printed_pages' => $r['printed_pages'] ?? null,
                'keys' => array_values(array_diff(array_unique(array_merge($prevKeys, $keys)), $clearedKeys)),
                'edits_hash' => $r['edits_hash'] ?? null,
                'sections' => $meta, 'stored_at' => now()->toIso8601String(),
            ];
            if ($at === null) {
                $entries[] = $entry;
            } else {
                $entries[$at] = $entry;
            }
            $written++;
        }

        // Remove stale entries belonging to this same textbook whose concepts were hidden/superseded in lms_concept;
        // curriculum-generated and AI-generated entries are never touched.
        $activeOwnConceptIds = DB::table('lms_concept')
            ->where('chapter_id', $chapterId)
            ->where('textbook_document_id', $documentId)
            ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))
            ->pluck('id')
            ->map(fn ($cid) => (int) $cid)
            ->flip()
            ->all();
        if ($activeOwnConceptIds !== []) {
            $entries = array_values(array_filter($entries, static function ($e) use ($documentId, $activeOwnConceptIds) {
                $ownerDoc = (int) ($e['textbook_source']['document_id'] ?? 0);
                $cid = (int) ($e['concept']['concept_id'] ?? 0);
                if ($ownerDoc === $documentId && $cid > 0 && !isset($activeOwnConceptIds[$cid])) {
                    return false;
                }

                return true;
            }));
        }

        $blob['concepts'] = array_values($entries);
        $blob['textbook_extraction'] = ['document_id' => $documentId, 'method' => 'textbook-intelligence-v2'];
        $json = json_encode($blob, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $columns = array_flip(Schema::getColumnListing('semantic_intelligence'));
        $colPayloads = $this->buildColumnPayloads($entries, $row);
        $createdRow = false;
        if ($row) {
            $updateData = array_intersect_key(
                $colPayloads + [
                    'full_intelegance_json' => $json,
                    'total_concepts' => max((int) $row->total_concepts, count($entries), $this->visibleConceptCount($chapterId)),
                    'updated_at' => now(),
                ],
                $columns
            );
            DB::table('semantic_intelligence')->where('id', $row->id)->update($updateData);
            $rowId = (int) $row->id;
        } else {
            $data = $colPayloads + [
                'extraction_id' => $extractionId, 'standard_id' => $target['standard_id'], 'subject_id' => $target['subject_id'], 'chapter_id' => $chapterId,
                'subject_name' => $target['subject_name'] ?? null,
                'standard' => preg_match('/\d{1,2}/', (string) ($target['standard_name'] ?? ''), $m) ? (int) $m[0] : null,
                'chapter_number' => preg_match('/\d{1,3}/', (string) ($ch['printed_number'] ?? ''), $m2) ? (int) $m2[0] : null,
                // The chapter's real concept count (Course Master reads this ahead of the rows), not only the textbook's own entries.
                'total_concepts' => max(count($entries), $this->visibleConceptCount($chapterId)), 'full_intelegance_json' => $json, 'qulity_flag' => 'textbook_rules',
                'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now(),
            ];
            $rowId = (int) DB::table('semantic_intelligence')->insertGetId(array_intersect_key($data, $columns));
            $createdRow = true;
        }

        // Read back what the Teach/Learn screen will read: every written concept is there once, under its own id.
        $readBack = json_decode((string) DB::table('semantic_intelligence')->where('id', $rowId)->value('full_intelegance_json'), true);
        $check = is_array($readBack) && is_array($readBack['concepts'] ?? null) ? $readBack['concepts'] : [];
        $count = [];
        $entryById = [];
        foreach ($check as $e) {
            $cid = (int) ($e['concept']['concept_id'] ?? 0);
            $count[$cid] = ($count[$cid] ?? 0) + 1;
            if ($cid > 0) {
                $entryById[$cid] = $e;
            }
        }
        foreach ($with as $r) {
            $conceptId = (int) $r['id'];
            if (($count[$conceptId] ?? 0) !== 1) {
                throw new TextbookStoreException('Concept Intelligence was not stored exactly once for this concept.', [(string) $r['name'] => ['The stored concept mapping is missing or duplicated.']]);
            }
            $storedEntry = $entryById[$conceptId] ?? [];
            if ((string) ($storedEntry['concept']['concept_name'] ?? '') !== (string) $r['name']) {
                throw new TextbookStoreException('Concept Intelligence is linked to the wrong stored concept.', [(string) $r['name'] => ['The concept id and stored name do not match.']]);
            }
            $storedKeys = array_flip((array) ($storedEntry['textbook_source']['keys'] ?? []));
            foreach ($r['intel']['sections'] as $sectionKey => $section) {
                $blobKey = TextbookConceptIntelligence::BLOB_KEY[$sectionKey] ?? null;
                $nonRejected = array_filter((array) ($section['items'] ?? []), static fn ($i) => empty($i['rejected']));
                if ($blobKey === null || ($section['status'] ?? '') === 'existing_system' || (int) ($section['count'] ?? 0) < 1 || $nonRejected === []) {
                    continue;
                }
                if (!isset($storedKeys[$blobKey]) && empty($storedEntry[$blobKey]) && !($sectionKey === 'overview' && !empty($storedEntry['concept']['definition']))) {
                    throw new TextbookStoreException('Concept Intelligence read-back validation failed.', [(string) $r['name'] => ['Approved section "' . $sectionKey . '" is missing from the stored concept.']]);
                }
            }
        }

        return ['status' => 'stored', 'concepts' => $written, 'sections' => $sections, 'created_row' => $createdRow, 'skipped_sections' => $skipped];
    }

    /** Visible concepts of a chapter: the rows Course Master lists (a NULL flag counts, 0 hides). */
    private function visibleConceptCount(int $chapterId): int
    {
        return (int) DB::table('lms_concept')->where('chapter_id', $chapterId)
            ->where(fn ($q) => $q->whereNull('concept_show_hide')->orWhere('concept_show_hide', '<>', 0))->count();
    }

    /**
     * Removes concept intelligence entries owned by a specific textbook from a chapter when that chapter is re-mapped
     * to another curriculum chapter, without touching entries created by curriculum or AI generators.
     *
     * @param list<int> $conceptIds
     */
    public function removeConceptsFromChapter(int $tenant, int $chapterId, array $conceptIds, int $documentId): void
    {
        if ($conceptIds === [] || !Schema::hasTable('semantic_intelligence')) {
            return;
        }
        $row = DB::table('semantic_intelligence')->where('sub_institute_id', $tenant)->where('chapter_id', $chapterId)->orderBy('id')->lockForUpdate()->first();
        if (!$row || !is_string($row->full_intelegance_json ?? null) || $row->full_intelegance_json === '') {
            return;
        }
        $blob = json_decode($row->full_intelegance_json, true);
        if (!is_array($blob) || !is_array($blob['concepts'] ?? null)) {
            return;
        }
        $removeSet = array_flip(array_map('intval', $conceptIds));
        $removeNames = [];
        $kept = [];
        $changed = false;
        foreach ($blob['concepts'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $cid = (int) ($entry['concept']['concept_id'] ?? 0);
            $ownerDoc = (int) ($entry['textbook_source']['document_id'] ?? 0);
            if ($cid > 0 && isset($removeSet[$cid]) && ($ownerDoc === 0 || $ownerDoc === $documentId)) {
                $changed = true;
                $cname = P::key((string) ($entry['concept']['concept_name'] ?? ''));
                if ($cname !== '') {
                    $removeNames[$cname] = true;
                }
                continue;
            }
            $kept[] = $entry;
        }
        if (!$changed) {
            return;
        }
        $blob['concepts'] = array_values($kept);
        $json = json_encode($blob, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $columns = array_flip(Schema::getColumnListing('semantic_intelligence'));
        $colPayloads = $this->buildColumnPayloads($blob['concepts'], $row, $removeSet, $removeNames);
        DB::table('semantic_intelligence')->where('id', $row->id)->update(array_intersect_key(
            $colPayloads + [
                'full_intelegance_json' => $json,
                'total_concepts' => max(count($kept), $this->visibleConceptCount($chapterId)),
                'updated_at' => now(),
            ],
            $columns
        ));
    }

    /**
     * Projects textbook-managed concept intelligence sections into each dedicated `semantic_intelligence` table
     * column (`knowledge`, `ability`, `skill`, ..., `assessment_rubrics`, `learning_objective`) while preserving
     * any curriculum-generated or AI-generated items already present in those columns.
     *
     * @param list<array<string,mixed>> $entries
     * @param array<int,mixed> $extraRemoveIds
     * @param array<string,bool> $extraRemoveNames
     * @return array<string,string|null>
     */
    private function buildColumnPayloads(array $entries, ?object $existingRow, array $extraRemoveIds = [], array $extraRemoveNames = []): array
    {
        $columnMap = [
            'knowledge' => 'knowledge_items',
            'ability' => 'abilities',
            'skill' => 'skills',
            'competency' => 'competencies',
            'blooms_level' => 'blooms',
            'dok' => 'dok',
            'prerequisites' => 'prerequisites',
            'misconceptions' => 'misconceptions',
            'real_world_applications' => 'real_world_applications',
            'pedagogy' => 'pedagogy_recommendations',
            'learning_objectives' => 'learning_objectives',
            'learning_outcomes' => 'learning_outcomes',
            'assessment_blueprint' => 'assessment_blueprint',
            'assessment_rubrics' => 'assessment_rubrics',
        ];

        $out = [];
        $mergedObjectives = [];
        foreach ($columnMap as $col => $blobKey) {
            $colManagedIds = $extraRemoveIds;
            $colManagedNames = $extraRemoveNames;
            $colEntries = [];
            foreach ($entries as $entry) {
                if (!is_array($entry) || empty($entry['textbook_source'])) {
                    continue;
                }
                $entryKeys = (array) ($entry['textbook_source']['keys'] ?? []);
                if (!in_array($blobKey, $entryKeys, true)) {
                    continue;
                }
                $cid = (int) ($entry['concept']['concept_id'] ?? 0);
                $cname = trim((string) ($entry['concept']['concept_name'] ?? ''));
                if ($cid > 0) {
                    $colManagedIds[$cid] = true;
                }
                if ($cname !== '') {
                    $colManagedNames[P::key($cname)] = true;
                }
                $colEntries[] = $entry;
            }

            $kept = [];
            if ($existingRow && is_string($existingRow->$col ?? null) && $existingRow->$col !== '') {
                $decoded = json_decode($existingRow->$col, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $itemCid = (int) ($item['concept_id'] ?? 0);
                        $itemOwnerName = $col === 'prerequisites'
                            ? P::key((string) ($item['_parent_concept'] ?? ''))
                            : P::key((string) ($item['concept_name'] ?? ''));
                        if (($itemCid > 0 && isset($colManagedIds[$itemCid])) || ($itemOwnerName !== '' && isset($colManagedNames[$itemOwnerName]))) {
                            continue;
                        }
                        $kept[] = $item;
                    }
                }
            }

            $added = [];
            foreach ($colEntries as $entry) {
                $val = $entry[$blobKey] ?? null;
                if (empty($val) || !is_array($val)) {
                    continue;
                }
                $cMeta = (array) ($entry['concept'] ?? []);
                $cid = (int) ($cMeta['concept_id'] ?? 0);
                $cname = trim((string) ($cMeta['concept_name'] ?? ''));
                $tid = isset($cMeta['topic_id']) ? (int) $cMeta['topic_id'] : null;
                $tname = isset($cMeta['topic_name']) ? trim((string) $cMeta['topic_name']) : '';
                $base = array_filter([
                    'concept_id' => $cid > 0 ? $cid : null,
                    'concept_name' => $cname !== '' ? $cname : null,
                    'topic_id' => ($tid !== null && $tid > 0) ? $tid : null,
                    'topic_name' => $tname !== '' ? $tname : null,
                ], static fn ($v) => $v !== null);

                if ($col === 'assessment_rubrics') {
                    $rubricItems = array_values(array_filter((array) ($val['items'] ?? []), 'is_array'));
                    if ($rubricItems !== []) {
                        $added[] = $base + ['items' => $rubricItems];
                    }
                    continue;
                }

                foreach ($val as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    if ($col === 'prerequisites') {
                        $prereqMeta = array_filter([
                            'concept_id' => $cid > 0 ? $cid : null,
                            '_parent_concept' => $cname !== '' ? $cname : null,
                            'topic_id' => ($tid !== null && $tid > 0) ? $tid : null,
                            'topic_name' => $tname !== '' ? $tname : null,
                        ], static fn ($v) => $v !== null);
                        $added[] = $item + $prereqMeta;
                    } else {
                        $added[] = $item + $base;
                    }
                }
            }

            $merged = array_merge($kept, $added);
            if ($col === 'learning_objectives') {
                $mergedObjectives = $merged;
            }
            $out[$col] = $merged !== []
                ? json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : null;
        }

        $objectiveLines = [];
        foreach ($mergedObjectives as $objItem) {
            $txt = trim((string) ($objItem['objective'] ?? ''));
            if ($txt !== '' && !in_array($txt, $objectiveLines, true)) {
                $objectiveLines[] = $txt;
            }
        }
        if ($objectiveLines === [] && $existingRow && is_string($existingRow->learning_objective ?? null) && trim($existingRow->learning_objective) !== '') {
            // Preserve non-textbook single-line objective when merged learning_objectives had no replacements.
            $out['learning_objective'] = trim((string) $existingRow->learning_objective);
        } else {
            $out['learning_objective'] = $objectiveLines !== [] ? implode("\n", $objectiveLines) : null;
        }

        return $out;
    }
}
