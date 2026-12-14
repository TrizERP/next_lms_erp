<?php

namespace App\Services\VideoGeneration;

/**
 * Everything the plan is allowed to know about a chapter, in teaching order, built ONLY from the school's stored sources:
 * textbook text, topics, concepts, Concept Intelligence (definitions, textbook evidence, real-world examples, misconceptions,
 * learning objectives), the linked curriculum and its learning outcomes. Nothing here names a chapter: it reads whatever chapter it is given.
 *
 * Teaching order = the topic order the school stored, then the concept order inside each topic. That order is the sequence the
 * plan must follow and the one the validator checks.
 */
class ChapterBrief
{
    /**
     * @param array<string,mixed> $chapter  SourceLoader::chapter()
     * @param array<string,mixed> $source   SourceLoader::load()
     * @return array{
     *   chapter:string, subject:string, standard:string, grade:int, level:array{avg_sentence_words:int,style:string},
     *   textbook:string, topics:list<array{id:int,name:string}>,
     *   concepts:list<array{id:int,order:int,name:string,topic:string,definition:string,difficulty:string,objectives:list<string>,evidence:list<string>,examples:list<string>,misconception:?string,related:list<string>}>,
     *   outcomes:list<array{code:string,text:string}>, curriculum:array{ids:list<int>,name:string,excerpt:string}, evidence_text:string
     * }
     */
    public function build(array $chapter, array $source): array
    {
        $textbook = '';
        foreach ($source['textbook'] ?? [] as $row) {
            $textbook .= trim((string) ($row['md_content'] ?? '')) . "\n\n";
        }
        $textbook = trim($textbook);

        // Concept Intelligence by concept name (its own concept ids are slugs, not the numeric ids the school uses).
        $intel = [];
        foreach ($source['semantic'] ?? [] as $row) {
            $json = json_decode((string) ($row['full_intelegance_json'] ?? ''), true);
            foreach ((array) ($json['concepts'] ?? []) as $c) {
                $name = $this->key((string) ($c['concept']['concept_name'] ?? ''));
                if ($name !== '') {
                    $intel[$name] = $c;
                }
            }
        }

        $topicOrder = [];
        $topics = [];
        foreach (array_values((array) ($source['topics'] ?? [])) as $i => $t) {
            $topicOrder[(int) $t['id']] = $i;
            $topics[] = ['id' => (int) $t['id'], 'name' => trim((string) $t['name'])];
        }

        $concepts = [];
        $evidenceText = '';
        foreach (array_values((array) ($source['concepts'] ?? [])) as $i => $c) {
            $name = trim((string) ($c['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $ci = $intel[$this->key($name)] ?? [];
            $evidence = [];
            foreach (array_slice((array) ($ci['evidence'] ?? []), 0, 8) as $e) {
                $q = trim((string) ($e['source_text'] ?? ''));
                if ($q !== '' && !in_array($q, $evidence, true) && count($evidence) < 2) {
                    $evidence[] = mb_substr($q, 0, 300);
                }
                $evidenceText .= ' ' . $q;
            }
            $examples = [];
            foreach (array_slice((array) ($ci['real_world_applications'] ?? []), 0, 2) as $a) {
                $e = trim((string) ($a['example'] ?? ''));
                if ($e !== '') {
                    $examples[] = mb_substr($e, 0, 260);
                }
            }
            $mis = (array) (($ci['misconceptions'] ?? [])[0] ?? []);
            $related = [];
            foreach (array_slice((array) ($ci['concept_relationships'] ?? []), 0, 4) as $r) {
                $related[] = trim((string) ($r['relation_type'] ?? '')) . ': ' . trim((string) ($r['target_concept'] ?? ''));
            }
            $topicId = (int) ($c['topic_id'] ?? 0);
            $concepts[] = [
                'id' => (int) $c['id'],
                'order' => ($topicOrder[$topicId] ?? 999) * 1000 + $i,
                'name' => $name,
                'topic' => (string) ($ci['topic_name'] ?? ($topics[$topicOrder[$topicId] ?? -1]['name'] ?? '')),
                'definition' => mb_substr(trim((string) (($c['definition'] ?? '') ?: ($c['description'] ?? ''))), 0, 420),
                'difficulty' => (string) ($ci['concept']['difficulty'] ?? ''),
                'objectives' => array_slice(array_values(array_filter(array_map(fn ($o) => trim((string) ($o['objective'] ?? '')), (array) ($ci['learning_objectives'] ?? [])))), 0, 3),
                'evidence' => $evidence,
                'examples' => $examples,
                'misconception' => ($mis['misconception'] ?? '') !== '' ? mb_substr((string) $mis['misconception'], 0, 200) . ' -> ' . mb_substr((string) ($mis['correction'] ?? ''), 0, 200) : null,
                'related' => $related,
            ];
        }
        usort($concepts, fn ($a, $b) => $a['order'] <=> $b['order']);

        $curriculum = $this->curriculum($chapter, $source, array_column($concepts, 'name'));
        $outcomes = [];
        foreach ((array) ($source['outcomes'] ?? []) as $o) {
            $text = trim((string) ($o['description'] ?? ''));
            if ($text !== '' && in_array((int) ($o['curriculum_id'] ?? 0), $curriculum['ids'], true)) {
                $outcomes[] = ['code' => trim((string) ($o['code'] ?? '')) ?: ('O' . (int) $o['id']), 'text' => mb_substr($text, 0, 320)];
            }
        }

        // The curriculum tags every outcome of the year with this chapter, so which ones really belong to it is decided from the chapter's own concepts.
        $outcomes = OutcomeRelevance::classify($outcomes, $concepts, $topics, (string) $chapter['chapter_name']);

        $grade = $this->grade((string) ($chapter['standard_name'] ?? ''));

        return [
            'chapter' => (string) $chapter['chapter_name'],
            'subject' => (string) ($chapter['subject_name'] ?? ''),
            'standard' => (string) ($chapter['standard_name'] ?? ''),
            'grade' => $grade,
            'level' => $this->level($grade),
            'textbook' => $textbook,
            'topics' => $topics,
            'concepts' => $concepts,
            'outcomes' => $outcomes,
            'curriculum' => $curriculum,
            'evidence_text' => $evidenceText,
        ];
    }

    /**
     * What the voice analysis needs from the chapter: the concepts and how hard each one is (0 easy to 1 hard), so harder concepts are spoken more slowly.
     *
     * @param array<string,mixed> $chapter
     * @param array<string,mixed> $source SourceLoader::load()
     * @return array{concepts:list<array{id:int,name:string}>,concept_difficulty:list<array{concept_id:int,score:float}>}
     */
    public static function voiceSource(array $chapter, array $source): array
    {
        $brief = (new self())->build($chapter, $source);
        $score = ['easy' => 0.2, 'medium' => 0.55, 'moderate' => 0.55, 'hard' => 0.9, 'difficult' => 0.9];

        return [
            'concepts' => array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name']], $brief['concepts']),
            'concept_difficulty' => array_map(fn ($c) => ['concept_id' => $c['id'], 'score' => $score[strtolower($c['difficulty'])] ?? 0.5], $brief['concepts']),
        ];
    }

    /** The grade number out of a standard name such as "9", "Grade 9" or "Std 9 - A"; 9 when none can be read. */
    public function grade(string $standardName): int
    {
        return preg_match('/\d{1,2}/', $standardName, $m) ? max(1, min(12, (int) $m[0])) : 9;
    }

    /** @return array{avg_sentence_words:int,style:string} */
    public function level(int $grade): array
    {
        foreach ((array) config('video_visuals.levels') as $l) {
            if ($grade >= $l['grades'][0] && $grade <= $l['grades'][1]) {
                return ['avg_sentence_words' => $l['avg_sentence_words'], 'style' => $l['style']];
            }
        }

        return ['avg_sentence_words' => 18, 'style' => ''];
    }

    /** Lower-cased letters and digits only: the one spelling used to compare names and quotes. */
    public function key(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s)));
    }

    /**
     * Relevant textbook passages for a set of concepts (so outline/author see actual stories, numbers, and activities,
     * not just tiny 300-character snippets). Paragraphs are returned in textbook order within the character budget.
     *
     * @param array<string,mixed> $brief
     * @param list<array<string,mixed>> $concepts
     */
    public function textbookPassages(array $brief, array $concepts, int $maxChars = 5500): string
    {
        $textbook = trim((string) ($brief['textbook'] ?? ''));
        if ($textbook === '') {
            return '';
        }
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $textbook) ?: []), fn ($p) => mb_strlen($p) > 25));
        if ($paragraphs === []) {
            return mb_substr($textbook, 0, $maxChars);
        }

        // Collect keywords from the target concepts, their topics, definitions, examples, and evidence.
        $needles = [];
        foreach ($concepts as $c) {
            $blob = implode(' ', [
                (string) ($c['name'] ?? ''),
                (string) ($c['topic'] ?? ''),
                (string) ($c['definition'] ?? ''),
                implode(' ', (array) ($c['evidence'] ?? [])),
                implode(' ', (array) ($c['examples'] ?? [])),
            ]);
            foreach (preg_split('/[^a-z0-9]+/i', mb_strtolower($blob), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                if (mb_strlen($w) >= 4) {
                    $needles[$w] = true;
                }
            }
        }

        if ($needles === []) {
            return mb_substr($textbook, 0, $maxChars);
        }

        $scored = [];
        foreach ($paragraphs as $i => $p) {
            $words = array_unique(preg_split('/[^a-z0-9]+/i', mb_strtolower($p), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $hits = count(array_intersect_key(array_flip($words), $needles));
            // Give a small boost to concrete Example / Activity / Curiosity / Extension boxes.
            if ($hits > 0 && preg_match('/\b(example|activity|curiosity|extension|pause)\b/i', $p)) {
                $hits += 2;
            }
            $scored[$i] = $hits;
        }
        arsort($scored);

        $chosen = [];
        $size = 0;
        foreach (array_keys($scored) as $i) {
            if ($scored[$i] === 0) {
                break;
            }
            $clean = preg_replace('/!\[[^\]]*\]\([^)]+\)/', '', $paragraphs[$i]) ?? $paragraphs[$i];
            $clean = trim($clean);
            if ($clean === '') {
                continue;
            }
            $len = mb_strlen($clean);
            if ($size + $len > $maxChars && $chosen !== []) {
                continue;
            }
            $chosen[$i] = mb_substr($clean, 0, 1400);
            $size += mb_strlen($chosen[$i]);
            if ($size >= $maxChars) {
                break;
            }
        }
        ksort($chosen);

        return implode("\n\n", $chosen);
    }

    /**
     * Compact digest of the chapter's textbook headings, stories, examples, and key paragraphs for the outline step.
     *
     * @param array<string,mixed> $brief
     */
    public function outlineDigest(array $brief, int $maxChars = 5000): string
    {
        $textbook = trim((string) ($brief['textbook'] ?? ''));
        if ($textbook === '') {
            return '';
        }
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/u', $textbook) ?: [])));
        $picked = [];
        $size = 0;
        foreach ($paragraphs as $i => $p) {
            $clean = trim((string) preg_replace('/!\[[^\]]*\]\([^)]+\)/', '', $p));
            if ($clean === '') {
                continue;
            }
            $important = $i <= 2 || $i >= count($paragraphs) - 2 || preg_match('/^(#+|>|\*\*)|example|activity|why |how /i', $clean);
            if (!$important) {
                continue;
            }
            $snippet = mb_substr($clean, 0, 420);
            if ($size + mb_strlen($snippet) > $maxChars) {
                break;
            }
            $picked[] = $snippet;
            $size += mb_strlen($snippet) + 2;
        }

        return implode("\n\n", $picked);
    }

    /** @return array{ids:list<int>,name:string,excerpt:string} */
    private function curriculum(array $chapter, array $source, array $conceptNames): array
    {
        $ok = array_values(array_filter((array) ($source['curricula'] ?? []), function ($c) use ($chapter) {
            return (int) ($c['sub_institute_id'] ?? 0) === (int) $chapter['sub_institute_id']
                && (empty($c['standard_id']) || (int) $c['standard_id'] === (int) $chapter['standard_id'])
                && (empty($c['subject_id']) || (int) $c['subject_id'] === (int) $chapter['subject_id'])
                && (($c['status'] ?? '') === '' || in_array(strtolower((string) $c['status']), ['active', '1'], true));
        }));
        if ($ok === []) {
            return ['ids' => [], 'name' => '', 'excerpt' => ''];
        }
        $ids = array_map(fn ($c) => (int) $c['id'], $ok);
        $docIds = array_map(fn ($c) => (int) ($c['extraction_id'] ?? 0), $ok);
        $needles = array_values(array_filter(array_map('mb_strtolower', array_merge([(string) $chapter['chapter_name']], array_slice($conceptNames, 0, 20)))));
        $excerpt = '';
        foreach ((array) ($source['curriculum_docs'] ?? []) as $doc) {
            if (!in_array((int) $doc['id'], $docIds, true)) {
                continue;
            }
            foreach (preg_split('/\n\s*\n/u', (string) ($doc['md_content'] ?? '')) ?: [] as $para) {
                $low = mb_strtolower($para);
                foreach ($needles as $n) {
                    if ($n !== '' && mb_strpos($low, $n) !== false) {
                        $excerpt .= trim($para) . "\n\n";
                        break;
                    }
                }
                if (mb_strlen($excerpt) >= 3000) {
                    break 2;
                }
            }
        }

        return ['ids' => $ids, 'name' => mb_substr(trim((string) ($ok[0]['curriculum_name'] ?? '')), 0, 200), 'excerpt' => mb_substr(trim($excerpt), 0, 3000)];
    }
}
