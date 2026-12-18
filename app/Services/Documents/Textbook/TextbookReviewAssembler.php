<?php

namespace App\Services\Documents\Textbook;

/**
 * Turns the builder's proposal plus the reviewer's saved edits into the review the screens show.
 *
 * Pure: it reads no database. The caller passes the curriculum's chapters ($options) and what is already stored
 * for the mapped chapters ($existing), so the same code serves the review screen, the approval and the tests.
 *
 * Coverage statuses (a chapter is never "covered" because some topics were found):
 *   not_extracted    no topic and no concept was found
 *   needs_attention  not mapped to a curriculum chapter, pages without text, passages that could not be placed,
 *                    or a warning from the extraction
 *   partial          mapped and readable, but items still need review or some topics have no concept
 *   covered          none of the above
 */
final class TextbookReviewAssembler
{
    /** The topic and concept names of a proposed chapter: what the book says the chapter is about. */
    private function vocabOf(array $c): string
    {
        $out = [];
        foreach ((array) ($c['topics'] ?? []) as $t) {
            $out[] = (string) ($t['name'] ?? '');
            foreach ((array) ($t['concepts'] ?? []) as $k) {
                $out[] = (string) ($k['name'] ?? '');
            }
        }

        return implode(' ', array_slice(array_filter($out), 0, 80));
    }

    public function __construct(private readonly TextbookChapterMatcher $matcher = new TextbookChapterMatcher())
    {
    }

    /**
     * @param array<string,mixed> $proposal builder output
     * @param array<string,mixed> $edits saved reviewer edits (TextbookReviewEdits)
     * @param list<array{id:int,name:string,sort_order:?int,has_topics:bool}> $options
     * @param array<int,array{topics:list<array{id:int,name:string,main_topic_id:int}>,concepts:list<array{id:int,name:string,topic_id:?int}>}> $existing by chapter_id
     * @param array<string,array<string,int>> $stored per chapter key: counts confirmed in the database
     * @param array<string,array{id:int,name:string}> $own chapter key => the textbook's own chapter row (a chapter stored before it was mapped)
     * @param array<string,array{chapter_id:?int,topics:array<string,array<string,mixed>>,concepts:array<string,array<string,mixed>>,intel_keys?:array<string,bool>}> $actualStored actual database rows keyed by chapter key and item key
     * @return array{chapters:list<array<string,mixed>>,totals:array<string,int|null>}
     */
    public function assemble(array $proposal, array $edits, array $options, array $existing, array $stored = [], array $own = [], array $actualStored = []): array
    {
        $editsByKey = [];
        foreach ((array) ($edits['chapters'] ?? []) as $e) {
            if (isset($e['key'])) {
                $editsByKey[(string) $e['key']] = $e;
            }
        }

        $chapters = (array) ($proposal['chapters'] ?? []);
        $auto = $this->matcher->match(
            array_map(fn ($c) => ['key' => $c['key'], 'printed_number' => $c['printed_number'] ?? null, 'name' => $c['name'], 'vocab' => $this->vocabOf($c)], $chapters),
            $options
        );
        $optionIds = array_column($options, 'name', 'id');

        $out = [];
        $extracted = ['topics' => 0, 'subtopics' => 0, 'concepts' => 0];
        foreach ($chapters as $chapterOrder => $c) {
            $key = (string) $c['key'];
            $ed = $editsByKey[$key] ?? [];
            $skip = (bool) ($ed['skip'] ?? false);

            $mapping = $auto[$key];
            if (isset($c['selected_chapter_id'])) {
                $selectedId = (int) $c['selected_chapter_id'];
                $selected = null;
                foreach ($options as $option) {
                    if ((int) $option['id'] === $selectedId) {
                        $selected = $option;
                        break;
                    }
                }
                if ($selected === null) {
                    throw new TextbookStoreException('The selected curriculum chapter is no longer available.', [$key => ['Reload the textbook review and select a valid chapter.']], 409);
                }
                $mapping = ['chapter_id' => $selectedId, 'chapter_name' => (string) $selected['name'], 'status' => 'selected', 'score' => 1.0, 'candidates' => [], 'reason' => null];
            }
            if (array_key_exists('chapter_id', $ed)) {
                if ($ed['chapter_id'] === null) {
                    $mapping = ['chapter_id' => null, 'chapter_name' => null, 'status' => 'unmatched', 'score' => null, 'candidates' => $mapping['candidates'], 'reason' => $mapping['reason'] ?? null];
                } else {
                    $chosen = (int) $ed['chapter_id'];
                    if (isset($optionIds[$chosen])) {
                        $mapping = ['chapter_id' => $chosen, 'chapter_name' => $optionIds[$chosen], 'status' => 'manual', 'score' => null, 'candidates' => $mapping['candidates'], 'reason' => null];
                    }
                }
            }
            if ($skip) {
                $mapping['status'] = 'skipped';
            }

            $dbChapter = $actualStored[$key] ?? ['chapter_id' => null, 'topics' => [], 'concepts' => []];
            $chapterId = $mapping['chapter_id'];
            $ownId = $own[$key]['id'] ?? null;
            $targetChapterId = $chapterId ?? $ownId;

            [$topics, $counts] = $this->effectiveTopics($c, $ed, $dbChapter, $targetChapterId);
            $extracted['topics'] += $counts['topics'];
            $extracted['subtopics'] += $counts['subtopics'];
            $extracted['concepts'] += $counts['concepts'];

            // An unmapped chapter that was stored earlier is compared with its own chapter row, so storing again adds no duplicates.
            $lookup = $chapterId ?? $ownId;
            if ($lookup !== null && isset($existing[$lookup])) {
                $this->matchExisting($topics, $existing[$lookup]);
            } else {
                $this->markAllNew($topics);
            }

            $chapterStored = $stored[$key] ?? [];
            if (($dbChapter['topics'] ?? []) !== [] || ($dbChapter['concepts'] ?? []) !== []) {
                $dbTopicCount = 0;
                $dbSubtopicCount = 0;
                foreach ($dbChapter['topics'] as $dbTopic) {
                    if ((int) ($dbTopic['main_topic_id'] ?? 0) === 0) {
                        $dbTopicCount++;
                    } else {
                        $dbSubtopicCount++;
                    }
                }
                $chapterStored = [
                    'topics' => $dbTopicCount,
                    'subtopics' => $dbSubtopicCount,
                    'concepts' => count($dbChapter['concepts']),
                ];
            }

            $pageFrom = (int) ($c['page_from'] ?? 0);
            $pageTo = (int) ($c['page_to'] ?? $pageFrom);
            $pages = ['from' => $pageFrom, 'to' => $pageTo, 'count' => max(0, $pageTo - $pageFrom + 1)];
            $flagged = array_values((array) ($c['flagged'] ?? []));

            $out[] = [
                'key' => $key,
                'chapter_order' => $chapterOrder,
                'printed_number' => $c['printed_number'] ?? null,
                'name' => $c['name'],
                'pages' => $pages,
                'mapping' => $mapping,
                'skip' => $skip,
                'own_chapter_id' => $ownId,
                'coverage' => $this->coverage($c, $mapping, $skip, $pages, $topics, $counts, $flagged, $chapterStored, $ownId !== null, $dbChapter),
                'topics' => $topics,
                'intro' => $c['intro'] ?? null,
                'flagged' => $flagged,
            ];
        }

        return ['chapters' => $out, 'totals' => $this->totals($out, $extracted, $stored, $actualStored)];
    }

    // ------------------------------------------------------------------ effective tree (edits applied)

    /**
     * @param array<string,mixed> $chapter
     * @param array<string,mixed> $edit
     * @param array<string,mixed> $dbChapter
     * @return array{0:list<array<string,mixed>>,1:array{topics:int,subtopics:int,concepts:int}}
     */
    private function effectiveTopics(array $chapter, array $edit, array $dbChapter = [], ?int $targetChapterId = null): array
    {
        $topicEdits = [];
        $allConceptEdits = [];
        $allSubtopicEdits = [];
        foreach ((array) ($edit['topics'] ?? []) as $te) {
            $tKey = (string) $te['key'];
            $topicEdits[$tKey] = $te;
            foreach ((array) ($te['concepts'] ?? []) as $ce) {
                if (isset($ce['key'])) {
                    $ck = (string) $ce['key'];
                    $allConceptEdits[$ck] = isset($allConceptEdits[$ck]) ? $this->mergeConceptEdit($allConceptEdits[$ck], $ce) : $ce;
                }
            }
            foreach ((array) ($te['subtopics'] ?? []) as $se) {
                if (isset($se['key'])) {
                    $sk = (string) $se['key'];
                    $allSubtopicEdits[$sk] = $se;
                    foreach ((array) ($se['concepts'] ?? []) as $sce) {
                        if (isset($sce['key'])) {
                            $ck = (string) $sce['key'];
                            $allConceptEdits[$ck] = isset($allConceptEdits[$ck]) ? $this->mergeConceptEdit($allConceptEdits[$ck], $sce) : $sce;
                        }
                    }
                }
            }
        }
        $dbTopics = (array) ($dbChapter['topics'] ?? []);
        $dbConcepts = (array) ($dbChapter['concepts'] ?? []);
        $counts = ['topics' => 0, 'subtopics' => 0, 'concepts' => 0];
        $topics = [];
        $moves = [];
        $mergedTopics = [];

        foreach ((array) ($chapter['topics'] ?? []) as $t) {
            $counts['topics']++;
            $te = $topicEdits[(string) $t['key']] ?? [];
            $topic = $this->topicItem($t, $te, $dbTopics[(string) $t['key']] ?? null);
            $topic['concepts'] = $this->conceptItems((array) ($t['concepts'] ?? []), $allConceptEdits, (string) $t['key'], $counts, $moves, $dbConcepts);
            $subEdits = [];
            foreach ((array) ($te['subtopics'] ?? []) as $se) {
                $subEdits[(string) $se['key']] = $se;
            }
            $topic['subtopics'] = [];
            foreach ((array) ($t['subtopics'] ?? []) as $s) {
                $counts['subtopics']++;
                $sk = (string) $s['key'];
                $se = $allSubtopicEdits[$sk] ?? ($subEdits[$sk] ?? []);
                $sub = $this->topicItem($s, $se, $dbTopics[$sk] ?? null);
                $sub['concepts'] = $this->conceptItems((array) ($s['concepts'] ?? []), $allConceptEdits, $sk, $counts, $moves, $dbConcepts);
                $topic['subtopics'][] = $sub;
            }
            if (!empty($te['merge_into'])) {
                $mergedTopics[(string) $t['key']] = (string) $te['merge_into'];
            }
            $topics[] = $topic;
        }

        $topics = $this->applyTopicMerges($topics, $mergedTopics);
        $topics = $this->applyMoves($topics, $moves);

        // Apply saved ordering for topics, subtopics, and concepts.
        if (!empty($edit['topic_order']) && is_array($edit['topic_order'])) {
            $topics = $this->sortByKeyOrder($topics, $edit['topic_order']);
        }
        foreach ($topics as &$t) {
            $te = $topicEdits[(string) $t['key']] ?? [];
            if (!empty($te['concept_order']) && is_array($te['concept_order'])) {
                $t['concepts'] = $this->sortByKeyOrder($t['concepts'], $te['concept_order']);
            }
            if (!empty($te['subtopic_order']) && is_array($te['subtopic_order'])) {
                $t['subtopics'] = $this->sortByKeyOrder($t['subtopics'], $te['subtopic_order']);
            }
            foreach ($t['subtopics'] as &$s) {
                $se = $allSubtopicEdits[(string) $s['key']] ?? [];
                if (!empty($se['concept_order']) && is_array($se['concept_order'])) {
                    $s['concepts'] = $this->sortByKeyOrder($s['concepts'], $se['concept_order']);
                }
            }
            unset($s);
        }
        unset($t);

        $this->annotateDbSyncState($topics, $dbTopics, $dbConcepts, $targetChapterId);

        return [array_values($topics), $counts];
    }

    /** @param array<string,mixed> $a @param array<string,mixed> $b @return array<string,mixed> */
    private function mergeConceptEdit(array $a, array $b): array
    {
        $m = array_merge($a, $b);
        if (isset($a['intelligence']) || isset($b['intelligence'])) {
            $i = (array) ($a['intelligence'] ?? []);
            foreach ((array) ($b['intelligence'] ?? []) as $sec => $refs) {
                foreach ((array) $refs as $ref => $d) {
                    $i[$sec][$ref] = array_merge((array) ($i[$sec][$ref] ?? []), (array) $d);
                }
            }
            $m['intelligence'] = $i;
        }

        return $m;
    }

    /** @param list<array<string,mixed>> $items @param list<mixed> $order @return list<array<string,mixed>> */
    private function sortByKeyOrder(array $items, array $order): array
    {
        $rank = [];
        foreach ($order as $idx => $k) {
            if (is_string($k) && !isset($rank[$k])) {
                $rank[$k] = $idx;
            }
        }
        if ($rank === []) {
            return array_values($items);
        }
        $origPos = [];
        foreach ($items as $idx => $item) {
            $origPos[(string) $item['key']] = $idx;
        }
        usort($items, static function (array $a, array $b) use ($rank, $origPos): int {
            $ka = (string) $a['key'];
            $kb = (string) $b['key'];
            $ra = $rank[$ka] ?? (PHP_INT_MAX - 100000 + ($origPos[$ka] ?? 0));
            $rb = $rank[$kb] ?? (PHP_INT_MAX - 100000 + ($origPos[$kb] ?? 0));

            return $ra <=> $rb;
        });

        return array_values($items);
    }

    /**
     * Marks `dirty_vs_db` on every topic, subtopic, and concept that is already stored in DB, comparing
     * name, parent relationship, ordering, chapter mapping, description/definition, and inclusion/approval.
     *
     * @param list<array<string,mixed>> $topics
     * @param array<string,array<string,mixed>> $dbTopics
     * @param array<string,array<string,mixed>> $dbConcepts
     */
    private function annotateDbSyncState(array &$topics, array $dbTopics, array $dbConcepts, ?int $targetChapterId): void
    {
        $order = 0;
        foreach ($topics as &$t) {
            $tActive = !empty($t['included']) && !empty($t['approved']);
            $tDb = $dbTopics[(string) $t['key']] ?? null;
            if ($tDb !== null) {
                $t['dirty_vs_db'] = !$tActive
                    || ($targetChapterId !== null && (int) $tDb['chapter_id'] !== $targetChapterId)
                    || (string) $tDb['name'] !== (string) $t['name']
                    || (int) $tDb['main_topic_id'] !== 0
                    || (string) ($tDb['textbook_parent_key'] ?? '') !== ''
                    || (int) ($tDb['textbook_order'] ?? -1) !== $order;
            } else {
                $t['dirty_vs_db'] = false;
            }
            if ($tActive) {
                $order++;
            }
            foreach ($t['concepts'] as $cOrder => &$c) {
                $cActive = $tActive && !empty($c['included']) && !empty($c['approved']);
                $cDb = $dbConcepts[(string) $c['key']] ?? null;
                if ($cDb !== null) {
                    $c['dirty_vs_db'] = !$cActive
                        || ($targetChapterId !== null && (int) $cDb['chapter_id'] !== $targetChapterId)
                        || (string) $cDb['name'] !== (string) $c['name']
                        || (string) ($cDb['description'] ?? '') !== (string) ($c['description'] ?? '')
                        || (string) ($cDb['definition'] ?? '') !== (string) ($c['definition'] ?? '')
                        || (string) ($cDb['textbook_parent_key'] ?? '') !== (string) $t['key']
                        || (int) ($cDb['textbook_order'] ?? -1) !== (int) $cOrder
                        || !empty($c['intelligence_edits']);
                } else {
                    $c['dirty_vs_db'] = false;
                }
            }
            unset($c);
            foreach ($t['subtopics'] as &$s) {
                $sActive = $tActive && !empty($s['included']) && !empty($s['approved']);
                $sDb = $dbTopics[(string) $s['key']] ?? null;
                if ($sDb !== null) {
                    $tDbId = $tDb !== null ? (int) $tDb['id'] : 0;
                    $s['dirty_vs_db'] = !$sActive
                        || ($targetChapterId !== null && (int) $sDb['chapter_id'] !== $targetChapterId)
                        || (string) $sDb['name'] !== (string) $s['name']
                        || ($tDbId > 0 && (int) $sDb['main_topic_id'] !== $tDbId)
                        || (string) ($sDb['textbook_parent_key'] ?? '') !== (string) $t['key']
                        || (int) ($sDb['textbook_order'] ?? -1) !== $order;
                } else {
                    $s['dirty_vs_db'] = false;
                }
                if ($sActive) {
                    $order++;
                }
                foreach ($s['concepts'] as $scOrder => &$c) {
                    $cActive = $sActive && !empty($c['included']) && !empty($c['approved']);
                    $cDb = $dbConcepts[(string) $c['key']] ?? null;
                    if ($cDb !== null) {
                        $c['dirty_vs_db'] = !$cActive
                            || ($targetChapterId !== null && (int) $cDb['chapter_id'] !== $targetChapterId)
                            || (string) $cDb['name'] !== (string) $c['name']
                            || (string) ($cDb['description'] ?? '') !== (string) ($c['description'] ?? '')
                            || (string) ($cDb['definition'] ?? '') !== (string) ($c['definition'] ?? '')
                            || (string) ($cDb['textbook_parent_key'] ?? '') !== (string) $s['key']
                            || (int) ($cDb['textbook_order'] ?? -1) !== (int) $scOrder
                            || !empty($c['intelligence_edits']);
                    } else {
                        $c['dirty_vs_db'] = false;
                    }
                }
                unset($c);
            }
            unset($s);
        }
        unset($t);
    }

    /** @param array<string,mixed> $base @param array<string,mixed> $edit @param array<string,mixed>|null $dbRow @return array<string,mixed> */
    private function topicItem(array $base, array $edit, ?array $dbRow = null): array
    {
        $name = isset($edit['name']) && trim((string) $edit['name']) !== '' ? trim((string) $edit['name']) : (string) $base['name'];
        $storedId = $dbRow !== null ? (int) $dbRow['id'] : null;
        $approved = array_key_exists('approved', $edit) ? (bool) $edit['approved'] : ($storedId !== null);

        return [
            'key' => (string) $base['key'],
            'name' => $name,
            'page' => $base['page'] ?? null,
            'evidence' => $base['evidence'] ?? null,
            'content' => $base['content'] ?? null,
            'match' => ['status' => 'new', 'existing_topic_id' => null, 'score' => null],
            'included' => (bool) ($edit['included'] ?? true),
            'approved' => $approved,
            'stored' => $storedId !== null,
            'stored_id' => $storedId,
            'dirty_vs_db' => false,
            'needs_review' => (bool) ($base['needs_review'] ?? false),
            'flags' => array_values((array) ($base['flags'] ?? [])),
            'concepts' => [],
            'subtopics' => [],
        ];
    }

    /**
     * @param list<array<string,mixed>> $concepts
     * @param list<array<string,mixed>> $edits
     * @param array{topics:int,subtopics:int,concepts:int} $counts
     * @param list<array{concept:array<string,mixed>,to:string,from:string}> $moves
     * @return list<array<string,mixed>>
     */
    private function conceptItems(array $concepts, array $editsByKey, string $ownerKey, array &$counts, array &$moves, array $dbConcepts = []): array
    {
        $byKey = $editsByKey;
        $items = [];
        $merged = [];
        foreach ($concepts as $c) {
            $counts['concepts']++;
            $ck = (string) $c['key'];
            $e = $byKey[$ck] ?? [];
            $dbRow = $dbConcepts[$ck] ?? null;
            $storedId = $dbRow !== null ? (int) $dbRow['id'] : null;
            $approved = array_key_exists('approved', $e) ? (bool) $e['approved'] : ($storedId !== null);
            $item = [
                'key' => $ck,
                'name' => isset($e['name']) && trim((string) $e['name']) !== '' ? trim((string) $e['name']) : (string) $c['name'],
                'description' => array_key_exists('description', $e) ? $e['description'] : ($c['description'] ?? null),
                'definition' => array_key_exists('definition', $e) ? $e['definition'] : ($c['definition'] ?? null),
                'kind' => $c['kind'] ?? 'explanation',
                'content' => $c['content'] ?? null,
                'printed_pages' => isset($c['printed_pages']) && is_array($c['printed_pages']) ? array_values($c['printed_pages']) : null,
                'page' => $c['page'] ?? null,
                'pages' => array_values((array) ($c['pages'] ?? [])),
                'evidence' => $c['evidence'] ?? null,
                'confidence' => (float) ($c['confidence'] ?? 0),
                'match' => ['status' => 'new', 'existing_concept_id' => null, 'score' => null],
                'included' => (bool) ($e['included'] ?? true),
                'approved' => $approved,
                'stored' => $storedId !== null,
                'stored_id' => $storedId,
                'dirty_vs_db' => false,
                'needs_review' => (bool) ($c['needs_review'] ?? false),
                'flags' => array_values((array) ($c['flags'] ?? [])),
                // A teacher's decisions on Concept Intelligence items; applied when the intelligence is built.
                'intelligence_edits' => is_array($e['intelligence'] ?? null) ? $e['intelligence'] : [],
            ];
            if (!empty($e['merge_into'])) {
                $merged[$item['key']] = [$item, (string) $e['merge_into']];
                continue;
            }
            if (!empty($e['move_to_topic_key']) && $e['move_to_topic_key'] !== '__reset__') {
                $moves[] = ['concept' => $item, 'to' => (string) $e['move_to_topic_key'], 'from' => $ownerKey];
                continue;
            }
            $items[$item['key']] = $item;
        }
        // Merge duplicates inside the same owner: the merged concept's pages join the kept one.
        foreach ($merged as [$item, $into]) {
            if (isset($items[$into])) {
                $items[$into]['pages'] = array_values(array_unique(array_merge($items[$into]['pages'], $item['pages'])));
                if (($items[$into]['definition'] ?? null) === null && ($item['definition'] ?? null) !== null) {
                    $items[$into]['definition'] = $item['definition'];
                }
            } else {
                $items[$item['key']] = $item; // target is elsewhere or missing: keep rather than lose it
            }
        }

        return array_values($items);
    }

    /**
     * @param list<array<string,mixed>> $topics
     * @param array<string,string> $merged source topic key => target topic key
     * @return list<array<string,mixed>>
     */
    private function applyTopicMerges(array $topics, array $merged): array
    {
        if ($merged === []) {
            return $topics;
        }
        $index = [];
        foreach ($topics as $i => $t) {
            $index[$t['key']] = $i;
        }
        foreach ($merged as $from => $into) {
            if (!isset($index[$from], $index[$into]) || $from === $into) {
                continue;
            }
            $src = $topics[$index[$from]];
            $dst = &$topics[$index[$into]];
            $have = [];
            foreach ($dst['concepts'] as $c) {
                $have[TextbookNames::norm($c['name'])] = true;
            }
            foreach ($src['concepts'] as $c) {
                if (!isset($have[TextbookNames::norm($c['name'])])) {
                    $dst['concepts'][] = $c;
                }
            }
            foreach ($src['subtopics'] as $s) {
                $dst['subtopics'][] = $s;
            }
            unset($dst);
            $topics[$index[$from]]['__merged'] = true;
        }

        return array_values(array_filter($topics, fn ($t) => empty($t['__merged'])));
    }

    /**
     * @param list<array<string,mixed>> $topics
     * @param list<array{concept:array<string,mixed>,to:string,from:string}> $moves
     * @return list<array<string,mixed>>
     */
    private function applyMoves(array $topics, array $moves): array
    {
        foreach ($moves as $m) {
            $placed = false;
            foreach ($topics as &$t) {
                if ($t['key'] === $m['to']) {
                    $t['concepts'][] = $m['concept'];
                    $placed = true;
                    break;
                }
                foreach ($t['subtopics'] as &$s) {
                    if ($s['key'] === $m['to']) {
                        $s['concepts'][] = $m['concept'];
                        $placed = true;
                        break 2;
                    }
                }
                unset($s);
            }
            unset($t);
            if (!$placed) {
                // Unknown target: put it back where it came from so nothing is lost.
                foreach ($topics as &$t) {
                    if ($t['key'] === $m['from']) {
                        $t['concepts'][] = $m['concept'];
                        break;
                    }
                    foreach ($t['subtopics'] as &$s) {
                        if ($s['key'] === $m['from']) {
                            $s['concepts'][] = $m['concept'];
                            break 2;
                        }
                    }
                    unset($s);
                }
                unset($t);
            }
        }

        return $topics;
    }

    // ------------------------------------------------------------------ match to what already exists

    /**
     * @param list<array<string,mixed>> $topics edited in place
     * @param array{topics:list<array{id:int,name:string,main_topic_id:int}>,concepts:list<array{id:int,name:string,topic_id:?int}>} $existing
     */
    private function matchExisting(array &$topics, array $existing): void
    {
        $subsByParent = [];
        $mainRows = [];
        $subRows = [];
        foreach ($existing['topics'] as $r) {
            if ((int) $r['main_topic_id'] > 0) {
                $subsByParent[(int) $r['main_topic_id']][] = $r;
                $subRows[] = $r;
            } else {
                $mainRows[] = $r;
            }
        }
        $mains = new TextbookNameIndex($mainRows);
        $allSubs = new TextbookNameIndex($subRows);
        $parentIndex = [];
        $concepts = new TextbookNameIndex($existing['concepts']);

        foreach ($topics as &$t) {
            $m = $mains->findTopic($t['name']);
            $mid = $m ? (int) $m['row']['id'] : null;
            $t['match'] = $m
                ? ['status' => 'matched', 'existing_topic_id' => $mid, 'existing_name' => (string) $m['row']['name'], 'score' => $m['score']]
                : ['status' => 'new', 'existing_topic_id' => null, 'existing_name' => null, 'score' => null];
            $this->matchConcepts($t['concepts'], $concepts);
            foreach ($t['subtopics'] as &$s) {
                $pool = $allSubs;
                if ($mid !== null && isset($subsByParent[$mid])) {
                    $pool = $parentIndex[$mid] ??= new TextbookNameIndex($subsByParent[$mid]);
                }
                $sm = $pool->findTopic($s['name']);
                $s['match'] = $sm
                    ? ['status' => 'matched', 'existing_topic_id' => (int) $sm['row']['id'], 'existing_name' => (string) $sm['row']['name'], 'score' => $sm['score']]
                    : ['status' => 'new', 'existing_topic_id' => null, 'existing_name' => null, 'score' => null];
                $this->matchConcepts($s['concepts'], $concepts);
            }
            unset($s);
        }
        unset($t);
    }

    /** @param list<array<string,mixed>> $items */
    private function matchConcepts(array &$items, TextbookNameIndex $pool): void
    {
        foreach ($items as &$c) {
            $m = $pool->find($c['name']);
            $c['match'] = $m
                ? ['status' => 'matched', 'existing_concept_id' => (int) $m['row']['id'], 'existing_name' => (string) $m['row']['name'], 'score' => $m['score']]
                : ['status' => 'new', 'existing_concept_id' => null, 'existing_name' => null, 'score' => null];
        }
        unset($c);
    }

    /** @param list<array<string,mixed>> $topics */
    private function markAllNew(array &$topics): void
    {
        // Already 'new' from topicItem / conceptItems; nothing to do. Kept so the intent is explicit.
    }

    // ------------------------------------------------------------------ coverage and totals

    /**
     * @param array<string,mixed> $chapter
     * @param array<string,mixed> $mapping
     * @param array{from:int,to:int,count:int} $pages
     * @param list<array<string,mixed>> $topics
     * @param array{topics:int,subtopics:int,concepts:int} $counts
     * @param list<array<string,mixed>> $flagged
     * @param array<string,int> $stored
     * @return array<string,mixed>
     */
    private function coverage(array $chapter, array $mapping, bool $skip, array $pages, array $topics, array $counts, array $flagged, array $stored, bool $hasOwnChapter = false, array $dbChapter = []): array
    {
        $matchedTopics = $newTopics = $matchedConcepts = $newConcepts = $review = $approved = 0;
        $includedTopics = $includedConcepts = $approvedTopics = $approvedConcepts = 0;
        $remainingUnstoredTopics = $remainingUnstoredConcepts = $remainingApprovedTopics = $remainingApprovedConcepts = 0;
        $pendingUpdates = 0;
        $topicsWithoutConcepts = 0;
        // Chapter -> topic -> concept built from headings: a topic without sub headings has no concepts by design.
        $headingsOnly = (($chapter['coverage']['hierarchy'] ?? '') === 'headings');
        $walk = function (array $items, bool $isConcept, bool $parentIncludedApproved = true) use (
            &$matchedTopics, &$newTopics, &$matchedConcepts, &$newConcepts, &$review, &$approved,
            &$includedTopics, &$includedConcepts, &$approvedTopics, &$approvedConcepts,
            &$remainingUnstoredTopics, &$remainingUnstoredConcepts, &$remainingApprovedTopics, &$remainingApprovedConcepts,
            &$pendingUpdates
        ) {
            foreach ($items as $i) {
                $isStored = !empty($i['stored']);
                if ($isStored && !empty($i['dirty_vs_db'])) {
                    $pendingUpdates++;
                }
                if (!$i['included']) {
                    continue;
                }
                if ($isConcept) {
                    $includedConcepts++;
                } else {
                    $includedTopics++;
                }
                if ($i['match']['status'] === 'matched') {
                    $isConcept ? $matchedConcepts++ : $matchedTopics++;
                } else {
                    $isConcept ? $newConcepts++ : $newTopics++;
                }
                $isApproved = !empty($i['approved']);
                if ($isApproved) {
                    $approved++;
                    if ($isConcept) {
                        $approvedConcepts++;
                    } else {
                        $approvedTopics++;
                    }
                } elseif ($i['needs_review']) {
                    $review++;
                }
                if (!$isStored) {
                    if ($isConcept) {
                        $remainingUnstoredConcepts++;
                        if ($isApproved && $parentIncludedApproved) {
                            $remainingApprovedConcepts++;
                        }
                    } else {
                        $remainingUnstoredTopics++;
                        if ($isApproved && $parentIncludedApproved) {
                            $remainingApprovedTopics++;
                        }
                    }
                }
            }
        };
        foreach ($topics as $t) {
            $tActive = !empty($t['included']) && !empty($t['approved']);
            $walk([$t], false, true);
            $walk($t['concepts'], true, $tActive);
            $conceptsUnder = count($t['concepts']);
            foreach ($t['subtopics'] as $s) {
                $sActive = $tActive && !empty($s['included']) && !empty($s['approved']);
                $walk([$s], false, $tActive);
                $walk($s['concepts'], true, $sActive);
                $conceptsUnder += count($s['concepts']);
            }
            if ($t['included'] && $conceptsUnder === 0 && !$headingsOnly) {
                $topicsWithoutConcepts++;
            }
        }
        $review += count($flagged);
        // Ready = what "approve" would approve without asking anyone; pending = needs a person (uncertain extraction).
        $isReady = static fn (array $i): bool => $i['included'] && !$i['needs_review'] && trim((string) $i['name']) !== '' && !empty($i['evidence']);
        $readyC = $pendingC = 0;
        $tally = function (array $concepts, bool $parentOk) use (&$readyC, &$pendingC, $isReady) {
            foreach ($concepts as $c) {
                if (!$c['included'] || $c['approved']) {
                    continue;
                }
                $parentOk && $isReady($c) ? $readyC++ : $pendingC++;
            }
        };
        foreach ($topics as $t) {
            $tOk = $t['included'] && ($t['approved'] || $isReady($t));
            $tally($t['concepts'], $tOk);
            foreach ($t['subtopics'] as $s) {
                $sOk = $tOk && $s['included'] && ($s['approved'] || $isReady($s));
                $tally($s['concepts'], $sOk);
            }
        }

        $noText = array_values(array_map('intval', (array) ($chapter['pages_without_text'] ?? [])));
        $warnings = array_values((array) ($chapter['warnings'] ?? []));
        $flags = [];
        if ($skip) {
            $flags[] = 'Skipped by the reviewer; nothing from this chapter is stored.';
        } elseif ($mapping['chapter_id'] === null) {
            $flags[] = $hasOwnChapter
                ? 'Stored under its own textbook chapter; not mapped to a curriculum chapter yet.'
                : 'Not mapped to a curriculum chapter yet. It can still be stored and mapped later.';
        }
        if ($noText !== []) {
            $flags[] = 'Pages without extracted text: ' . $this->ranges($noText) . '.';
        }
        if ($flagged !== []) {
            $flags[] = count($flagged) . ' passage(s) could not be placed under a topic.';
        }
        if ($headingsOnly) {
            // nothing to report: see above
        } elseif ($counts['topics'] > 0 && $counts['concepts'] === 0) {
            $flags[] = 'Topics were found but no concepts.';
        } elseif ($topicsWithoutConcepts > 0) {
            $flags[] = $topicsWithoutConcepts . ' topic(s) have no concepts.';
        }
        foreach ($warnings as $w) {
            $flags[] = (string) $w;
        }
        $detail = is_array($chapter['coverage'] ?? null) ? $chapter['coverage'] : null;
        $detailPartial = false;
        if ($detail !== null) {
            // Pages whose two readings differ (picture text) are information; only missing or unused prose needs attention.
            $detailPartial = ($detail['status'] ?? '') === 'partial' || (($detail['status'] ?? '') === 'review' && !empty($detail['untouched_pages']));
            if ((int) ($detail['unprocessed_section_count'] ?? 0) > 0) {
                $names = array_map(static fn ($u) => (string) $u['section'], array_slice((array) $detail['unprocessed_sections'], 0, 4));
                $flags[] = sprintf('%d section(s) with %d words of prose have no concept: %s%s.', (int) $detail['unprocessed_section_count'], (int) $detail['unprocessed_words'], implode('; ', $names), (int) $detail['unprocessed_section_count'] > 4 ? '; …' : '');
            }
            if (!empty($detail['thin_sections'])) {
                $flags[] = count($detail['thin_sections']) . ' long section(s) have concepts for only a small part of their text.';
            }
            if (!empty($detail['untouched_pages'])) {
                $flags[] = 'Pages with prose but no concept: ' . $this->ranges(array_map('intval', $detail['untouched_pages'])) . '.';
            }
            if (!empty($detail['ocr_review_pages'])) {
                $flags[] = 'Pages where the two readings differ, usually text inside pictures; the PDF text layer was used and is kept (check only if diagram text matters): ' . $this->ranges(array_map('intval', $detail['ocr_review_pages'])) . '.';
            }
            if ((int) ($detail['mapping_issues'] ?? 0) > 0) {
                $flags[] = (int) $detail['mapping_issues'] . ' concept(s) are on a page before their topic.';
            }
        }
        $storedTopicsCount = (int) ($stored['topics'] ?? 0) + (int) ($stored['subtopics'] ?? 0);
        $storedConceptsCount = (int) ($stored['concepts'] ?? 0);
        $storedCount = $storedTopicsCount + $storedConceptsCount;
        // Approvals applied in one step (approve all validated) are stored but are not in the saved review edits. A stored
        // record was approved by definition, so the chapter shows at least as many approved items as stored records.
        if ($storedCount > $approved) {
            $approved = $storedCount;
        }
        if ($storedCount > 0 && ($remainingApprovedTopics > 0 || $remainingApprovedConcepts > 0)) {
            $flags[] = 'Not every approved record is stored yet.';
        }

        if ($skip) {
            $storageStatus = 'skipped';
        } elseif ($storedCount === 0) {
            $storageStatus = 'not_stored';
        } elseif ($remainingUnstoredTopics === 0 && $remainingUnstoredConcepts === 0 && ($includedTopics + $includedConcepts) > 0) {
            $storageStatus = 'stored';
        } else {
            $storageStatus = 'partially_stored';
        }

        if ($counts['topics'] === 0 && $counts['concepts'] === 0) {
            $status = 'not_extracted';
            array_unshift($flags, 'No topics or concepts were extracted from this chapter.');
        } elseif ($skip || ($mapping['chapter_id'] === null) || $noText !== [] || $flagged !== [] || $warnings !== [] || $detailPartial) {
            $status = 'needs_attention';
        } elseif ($review > 0 || $topicsWithoutConcepts > 0 || (!$headingsOnly && $counts['topics'] > 0 && $counts['concepts'] === 0)) {
            $status = 'partial';
        } else {
            $status = 'covered';
        }

        return [
            'pages' => $pages['count'],
            'topics' => $counts['topics'],
            'subtopics' => $counts['subtopics'],
            'concepts' => $counts['concepts'],
            'included_topics' => $includedTopics,
            'included_concepts' => $includedConcepts,
            'approved_topics' => $approvedTopics,
            'approved_concepts' => $approvedConcepts,
            'matched_topics' => $matchedTopics,
            'new_topics' => $newTopics,
            'matched_concepts' => $matchedConcepts,
            'new_concepts' => $newConcepts,
            'review_items' => $review,
            'ready_concepts' => $readyC,
            'pending_concepts' => $pendingC,
            'approved' => $approved,
            'stored' => $storedCount,
            'stored_topics' => $storedTopicsCount,
            'stored_concepts' => $storedConceptsCount,
            'remaining_unstored_topics' => $remainingUnstoredTopics,
            'remaining_unstored_concepts' => $remainingUnstoredConcepts,
            'remaining_approved_topics' => $remainingApprovedTopics,
            'remaining_approved_concepts' => $remainingApprovedConcepts,
            'pending_updates' => $pendingUpdates,
            'storage_status' => $storageStatus,
            'status' => $status,
            'flags' => $flags,
            'detail' => $detail,
        ];
    }

    /**
     * @param list<array<string,mixed>> $chapters
     * @param array{topics:int,subtopics:int,concepts:int} $extracted
     * @param array<string,array<string,int>> $stored
     * @param array<string,array<string,mixed>> $actualStored
     * @return array<string,int|null>
     */
    private function totals(array $chapters, array $extracted, array $stored, array $actualStored = []): array
    {
        $t = [
            'chapters_detected' => count($chapters), 'chapters_matched' => 0, 'chapters_unmatched' => 0, 'chapters_skipped' => 0,
            'chapters_stored' => 0, 'chapters_partially_stored' => 0, 'chapters_unstored' => 0,
            'topics' => $extracted['topics'], 'subtopics' => $extracted['subtopics'], 'concepts' => $extracted['concepts'],
            'review_items' => 0, 'approved_topics' => 0, 'approved_concepts' => 0, 'stored_topics' => null, 'stored_concepts' => null,
            'remaining_unstored_topics' => 0, 'remaining_unstored_concepts' => 0,
            'remaining_approved_topics' => 0, 'remaining_approved_concepts' => 0,
            'pending_updates' => 0,
            'ready_concepts' => 0, 'pending_concepts' => 0,
        ];
        $sumStoredTopics = 0;
        $sumStoredConcepts = 0;
        $hasAnyStored = $stored !== [];
        foreach ($chapters as $c) {
            if ($c['skip']) {
                $t['chapters_skipped']++;
            } elseif ($c['mapping']['chapter_id'] !== null) {
                $t['chapters_matched']++;
            } else {
                $t['chapters_unmatched']++;
            }
            $cov = $c['coverage'];
            if (!$c['skip']) {
                if (($cov['storage_status'] ?? 'not_stored') === 'stored') {
                    $t['chapters_stored']++;
                } elseif (($cov['storage_status'] ?? 'not_stored') === 'partially_stored') {
                    $t['chapters_partially_stored']++;
                } else {
                    $t['chapters_unstored']++;
                }
                $t['ready_concepts'] += $cov['ready_concepts'];
                $t['pending_concepts'] += $cov['pending_concepts'];
                $t['remaining_unstored_topics'] += $cov['remaining_unstored_topics'] ?? 0;
                $t['remaining_unstored_concepts'] += $cov['remaining_unstored_concepts'] ?? 0;
                $t['remaining_approved_topics'] += $cov['remaining_approved_topics'] ?? 0;
                $t['remaining_approved_concepts'] += $cov['remaining_approved_concepts'] ?? 0;
            }
            $t['review_items'] += $cov['review_items'];
            $t['pending_updates'] += $cov['pending_updates'] ?? 0;
            $sumStoredTopics += (int) ($cov['stored_topics'] ?? 0);
            $sumStoredConcepts += (int) ($cov['stored_concepts'] ?? 0);
            if (($cov['stored'] ?? 0) > 0) {
                $hasAnyStored = true;
            }
            foreach ($c['topics'] as $topic) {
                $t['approved_topics'] += ($topic['included'] && $topic['approved']) ? 1 : 0;
                $t['approved_concepts'] += $this->approvedConcepts($topic['concepts']);
                foreach ($topic['subtopics'] as $s) {
                    $t['approved_topics'] += ($s['included'] && $s['approved']) ? 1 : 0;
                    $t['approved_concepts'] += $this->approvedConcepts($s['concepts']);
                }
            }
        }
        if ($hasAnyStored || $actualStored !== []) {
            $t['stored_topics'] = $sumStoredTopics;
            $t['stored_concepts'] = $sumStoredConcepts;
        }

        return $t;
    }

    /** @param list<array<string,mixed>> $concepts */
    private function approvedConcepts(array $concepts): int
    {
        return count(array_filter($concepts, fn ($c) => $c['included'] && $c['approved']));
    }

    /** @param list<int> $pages */
    private function ranges(array $pages): string
    {
        sort($pages);
        $out = [];
        $start = $prev = null;
        foreach ($pages as $p) {
            if ($start === null) {
                $start = $prev = $p;
            } elseif ($p === $prev + 1) {
                $prev = $p;
            } else {
                $out[] = $start === $prev ? (string) $start : "$start-$prev";
                $start = $prev = $p;
            }
        }
        if ($start !== null) {
            $out[] = $start === $prev ? (string) $start : "$start-$prev";
        }

        return implode(', ', array_slice($out, 0, 8)) . (count($out) > 8 ? ', ...' : '');
    }
}
