<?php

namespace App\Services\Documents\Textbook;

use App\Services\Documents\Textbook\TextbookPatterns as P;

/**
 * Concept Intelligence for one textbook concept, offline and rule based (no model, no network).
 *
 * The existing Concept Intelligence screen has 18 sections. For every concept this class answers, per section, one of:
 *  - a populated section: items taken from the textbook text (`extracted`), from the curriculum the textbook belongs to
 *    (`curriculum_mapped`), from the textbook's own structure (`structure`) or from a fixed rule over those (`rule_derived`);
 *  - a pending section, with the exact reason: `needs_ai` (cannot be written reliably without a language model) or
 *    `needs_manual` (the source text does not say it, so a teacher has to supply it).
 * Nothing is invented and nothing is a placeholder: a section the source cannot support stays empty and says why.
 *
 * Item shapes follow the blob the existing screen reads (`semantic_intelligence.full_intelegance_json.concepts[]`).
 */
final class TextbookConceptIntelligence
{
    public function __construct(private readonly TextbookContextDerivation $ctxd = new TextbookContextDerivation())
    {
    }

    /** The existing screen's section keys (config/lms_concept_intelligence_tabs.php); they are a contract. */
    public const SECTIONS = [
        'overview' => 'Overview', 'knowledge' => 'Knowledge', 'abilities' => 'Abilities', 'skills' => 'Skills', 'competencies' => 'Competencies',
        'blooms' => "Bloom's", 'dok' => 'DOK', 'prerequisites' => 'Prerequisites', 'misconceptions' => 'Misconceptions', 'realworld' => 'Real World',
        'pedagogy' => 'Pedagogy', 'objectives' => 'Objectives', 'outcomes' => 'Outcomes', 'blueprint' => 'Blueprint', 'rubrics' => 'Rubrics',
        'relationships' => 'Relationships', 'evidence' => 'Evidence', 'reasoning' => 'AI Reasoning',
    ];

    /** Where each section's items live in the stored concept entry. */
    public const BLOB_KEY = [
        'overview' => 'overview', 'knowledge' => 'knowledge_items', 'abilities' => 'abilities', 'skills' => 'skills', 'competencies' => 'competencies',
        'blooms' => 'blooms', 'dok' => 'dok', 'prerequisites' => 'prerequisites', 'misconceptions' => 'misconceptions', 'realworld' => 'real_world_applications',
        'pedagogy' => 'pedagogy_recommendations', 'objectives' => 'learning_objectives', 'outcomes' => 'learning_outcomes', 'blueprint' => 'assessment_blueprint',
        'rubrics' => 'assessment_rubrics', 'relationships' => 'concept_relationships', 'evidence' => 'evidence', 'reasoning' => 'agent_reasoning',
    ];

    private const PENDING = [
        'skills' => ['needs_ai', 'Naming the academic and practical skills a concept builds is a judgement; the textbook text does not list them and no language model is available offline.'],
        'dok' => ['needs_ai', 'Depth of Knowledge is a judgement about the task, not a property of the text; it cannot be set by a fixed rule without guessing.'],
        'objectives' => ['needs_ai', 'A concept-specific objective has to be written; the textbook gives none for this concept and no language model is available offline.'],
        'blueprint' => ['needs_ai', 'An assessment blueprint needs questions tied to this concept; textbook exercises are not captured under concepts and writing them needs a language model.'],
        'rubrics' => ['needs_ai', 'Rubric criteria have to be written against questions or tasks; none are captured for this concept and no language model is available offline.'],
        'reasoning' => ['needs_ai', 'AI reasoning is the output of the existing generator (cognitive, pedagogy, assessment, rubric reasoning); it needs a language model and is not produced offline.'],
    ];

    /** Bloom's taxonomy action verbs (base form). A fixed list: the level comes from the curriculum's own verb, never from a guess. */
    private const BLOOM = [
        'Remember' => ['define', 'list', 'name', 'recall', 'state', 'identify', 'recognise', 'recognize', 'label', 'memorise', 'memorize', 'repeat', 'know', 'tell', 'locate', 'match'],
        'Understand' => ['describe', 'explain', 'discuss', 'summarise', 'summarize', 'classify', 'compare', 'contrast', 'interpret', 'illustrate', 'understand', 'relate', 'estimate', 'predict', 'give', 'distinguish', 'appreciate', 'outline', 'paraphrase', 'infer'],
        'Apply' => ['apply', 'use', 'solve', 'demonstrate', 'calculate', 'compute', 'perform', 'carry', 'conduct', 'construct', 'draw', 'measure', 'prepare', 'show', 'operate', 'practise', 'practice', 'implement'],
        'Analyze' => ['analyse', 'analyze', 'examine', 'investigate', 'differentiate', 'organise', 'organize', 'categorise', 'categorize', 'deduce', 'attribute', 'question', 'break', 'survey'],
        'Evaluate' => ['evaluate', 'judge', 'justify', 'critique', 'assess', 'defend', 'argue', 'support', 'recommend', 'prioritise', 'prioritize', 'validate', 'debate'],
        'Create' => ['create', 'design', 'develop', 'plan', 'compose', 'formulate', 'invent', 'propose', 'devise', 'generate', 'produce', 'build', 'write', 'compile'],
    ];

    /**
     * @param array<string,mixed> $concept review concept item (name, content/description, pages, printed_pages, evidence, ...)
     * @param array<string,mixed> $ctx chapter, topic, siblings (list of [key,name,topic_key]), previous (name|null), outcome (array|null), curriculum (reason string|null)
     * @return array{sections:array<string,array<string,mixed>>,summary:array<string,int>,warnings:list<string>}
     */
    public function build(array $concept, array $ctx): array
    {
        $name = trim((string) ($concept['name'] ?? ''));
        // Layout markup such as _{India and Beyond} (a running header folded into a paragraph) is unwrapped, never quoted.
        $text = trim((string) preg_replace('/[_^]\{([^}]*)\}/u', '$1', (string) ($concept['content'] ?? $concept['description'] ?? '')));
        // The engine spaces punctuation off the word before it ("a wave ."); put it back so quotes read as printed.
        $text = (string) preg_replace('/\s+([.,;:!?])/u', '$1', $text);
        $sentences = $text === '' ? [] : array_values(array_filter(array_map('trim', P::sentences(P::norm($text))), fn ($s) => mb_strlen($s) >= 12));
        $pages = array_values(array_map('intval', (array) ($concept['pages'] ?? [])));
        $printed = isset($concept['printed_pages']) && is_array($concept['printed_pages']) ? array_values(array_map('intval', $concept['printed_pages'])) : null;

        $S = [];
        $warnings = [];
        $noText = 'The textbook has no text under this heading, so there is nothing to extract from.';
        $S['overview'] = $this->overview($name, $sentences, $noText);
        // A definition the reviewer wrote or approved on the concept wins over a sentence found in the text.
        $given = trim((string) ($concept['definition'] ?? ''));
        if ($given !== '' && $S['overview']['count'] > 0) {
            $S['overview']['items'][0]['definition'] = $given;
        }
        $keyTerms = is_array($concept['key_terms'] ?? null) ? $concept['key_terms'] : [];
        $S['knowledge'] = $this->knowledge($name, $sentences, $noText, $given, $keyTerms);
        $ctx['kind'] = $ctx['kind'] ?? ($concept['kind'] ?? '');
        // Figure and table labels folded into the paragraph are not statements to derive from.
        $stated = array_values(array_filter($sentences, fn ($x) => !$this->ctxd->isLabelText($x)));
        $d = $this->ctxd->derive($name, $stated, $given !== '' ? $given : $this->definitionSentence($name, $stated), $ctx);
        $mentions = $d['mentions'];
        $outcome = $this->outcomeSections($ctx);
        $tasks = $this->tasks($sentences);
        $S['abilities'] = $this->combine($this->abilities($outcome['abilities'], $tasks), $d['abilities'], 'Abilities derived from the concept\'s peers, stated cause or definition (rule based; each item names its basis).');
        $S['skills'] = $this->combine($this->skills($tasks, $outcome['abilities'], $noText), $d['skills'], 'Skills named by the verb of each derived ability (fixed verb to skill list).');
        $S['competencies'] = $outcome['competencies'];
        $S['blooms'] = $this->blooms($outcome['blooms'], array_merge($this->bloomFromText($name, $sentences, $given !== '' ? $given : null), $d['blooms']));
        $S['dok'] = $this->dok($S['blooms']);
        $siblings = (array) ($ctx['siblings'] ?? []);
        $earlier = [];
        foreach ($siblings as $sib) {
            if (P::key((string) ($sib['name'] ?? '')) === P::key($name)) {
                break;
            }
            $earlier[] = (string) ($sib['name'] ?? '');
        }
        $S['prerequisites'] = $this->combine($this->prerequisites($sentences, $siblings, $name, $noText, $earlier, $text), array_merge(array_map(fn ($e) => [
            'concept_name' => $e['name'], 'prerequisite_type' => 'earlier_' . $e['kind'] . '_named_in_text', 'basis' => $e['basis'], 'pages' => $e['pages'], 'provenance' => 'related_mapped',
        ], $d['earlier']), array_map(fn ($e) => [
            'concept_name' => $e['name'], 'prerequisite_type' => 'shares_vocabulary_with_earlier_concept', 'basis' => 'Its own text uses the same words (' . implode(', ', $e['shared']) . '); it does not name it, so this is for the teacher to confirm',
            'pages' => $e['pages'], 'provenance' => 'related_mapped', 'review' => true,
        ], $d['shared_earlier'])), 'Earlier concepts or topics (this chapter and earlier chapters) that the text names, and earlier concepts that use the same words (to confirm).');
        $S['misconceptions'] = $this->combine($this->misconceptions($sentences, $noText), array_merge($this->fromMentions($mentions, 'misconception', fn ($s) => preg_match('/\b(?:misconception|myth|wrongly|mistakenly|commonly\s+believed|not\s+(?:always\s+)?correct)\b/iu', $s) === 1, 'misconception'), $d['misconceptions']),
            'Misconceptions the textbook states about this concept elsewhere in the chapter, and confusion risks between peers (to confirm).');
        $S['realworld'] = $this->combine($this->realWorld($name, $sentences, $noText), $d['applications'],
            'Examples found in other concepts of this topic and chapter: those that name the concept, and topic-level ones that share its words (to confirm).');
        $S['pedagogy'] = $this->combine($this->pedagogy($sentences, $noText), array_merge($d['pedagogy'], $this->fromMentions($mentions, 'activity', fn ($s) => preg_match('/^(?:activity|observe|discuss|collect|draw|find\s+out|locate|identify|compare)\b/iu', $s) === 1, 'pedagogy', ['strategy' => 'Activity elsewhere in the chapter'])),
            'Teaching methods chosen from what the text states (peers, a cause, a definition) and activities of this chapter that name the concept.');
        $chap = $this->chapterCurriculum($ctx, $name, $text, $d['abilities'], $sentences);
        foreach (['competencies' => $chap['competencies'], 'outcomes' => $chap['outcomes']] as $k => $items) {
            if ($items === [] && $chap['note'] !== null && ($k === 'competencies' ? $S['competencies'] : $outcome['outcomes'])['count'] === 0) {
                $outcome[$k === 'competencies' ? 'competencies' : 'outcomes']['reason'] = $chap['note'];
                if ($k === 'competencies') {
                    $S['competencies']['reason'] = $chap['note'];
                }
            }
        }
        $S['competencies'] = $this->combine($S['competencies'], $chap['competencies'], 'Competencies of the mapped curriculum chapter that align with this concept (to confirm; chapter level, not concept specific).');
        // An outcome the mapper already linked to this concept is not offered a second time as a chapter-level one.
        $linked = array_map(static fn ($i) => mb_strtolower(trim((string) ($i['outcome'] ?? $i['description'] ?? ''))), (array) ($outcome['outcomes']['items'] ?? []));
        $chap['outcomes'] = array_values(array_filter($chap['outcomes'], static fn ($i) => !in_array(mb_strtolower(trim((string) $i['outcome'])), $linked, true)));
        $S['outcomes'] = $this->combine($outcome['outcomes'], $chap['outcomes'], 'Learning outcomes of the mapped curriculum chapter that align with this concept (to confirm; chapter level, not concept specific).');
        $S['objectives'] = $this->combine($this->objectives($outcome['outcomes'], $noText), $d['objectives'], 'Objectives written from each derived ability.');
        $S['blueprint'] = $this->blueprintFrom($this->blueprint($S['blooms']), $d['blueprint']);
        $S['rubrics'] = $d['rubrics'] === [] ? $this->pending('rubrics') : $this->combine($this->pending('rubrics'), $d['rubrics'], 'Criteria from the derived abilities on a fixed four-level scale; a rubric is a judgement, so it is for the teacher to confirm.');
        $S['relationships'] = $this->combine($this->relationships($name, $text, $ctx), $d['relationships'], 'Peers, earlier concepts and chapter sentences that name this concept (validated by name).');
        $S['knowledge'] = $this->combine($S['knowledge'], $this->fromMentions($mentions, 'knowledge', fn ($s) => preg_match('/\b(?:is|are|called|known\s+as|refers?\s+to|means?)\b/iu', $s) === 1, 'knowledge', [], 2),
            'Statements from other concepts of the chapter that name this concept; each keeps its own concept and page.');
        $S['evidence'] = $this->evidence($concept, $sentences, $pages, $printed);
        $S['reasoning'] = $this->trace($S, $d);
        $S = $this->fromExistingSystem($S, $ctx, $name);
        $S = $this->finish($S, count($mentions), $d['latin']);

        $ordered = [];
        foreach (self::SECTIONS as $k => $label) {
            $ordered[$k] = ['key' => $k, 'label' => $label] + $S[$k];
        }

        if ($text === '') {
            $warnings[] = 'No text under this heading; only the structure-based sections could be filled.';
        }
        if (!$d['latin']) {
            $warnings[] = 'The text is not in Latin script: wording cues (verbs, "for example") are not applied; only structure based sections (peers, joined names, earlier concepts) are derived.';
        }
        if ($printed === null) {
            $warnings[] = 'Printed page numbers could not be worked out (no contents page matched); only physical pages are shown.';
        }
        if (!empty($ctx['curriculum_reason'])) {
            $warnings[] = (string) $ctx['curriculum_reason'];
        }
        if (($ctx['outcome']['status'] ?? null) === 'suggested') {
            $warnings[] = 'A curriculum outcome matches only weakly; it is shown as a suggestion and will not be stored until confirmed.';
        }
        $warnings[] = 'Diagrams and tables are not captured as evidence; only the heading and text passages are.';

        return ['sections' => $ordered, 'summary' => $this->summarise($ordered), 'warnings' => $warnings];
    }

    /** Text fields a teacher may reword across all 18 sections; structure (pages, internal links) is never taken from the client. */
    public const EDITABLE = [
        'summary', 'definition', 'misconception', 'statement', 'root_cause', 'correction', 'question',
        'competency', 'outcome', 'objective', 'ability', 'skill', 'activity', 'strategy', 'why_effective',
        'example', 'application', 'knowledge', 'criterion', 'recommended_question', 'text', 'level',
        'description', 'basis', 'concept_name', 'source_text', 'assessment_type', 'bloom_level', 'dok_level',
        'marks', 'difficulty', 'source_concept', 'target_concept', 'relation_type', 'area',
    ];

    /** Default primary field when a teacher adds a manual item to a section. */
    private const MANUAL_PRIMARY_FIELD = [
        'overview' => 'summary',
        'knowledge' => 'knowledge',
        'abilities' => 'ability',
        'skills' => 'skill',
        'competencies' => 'competency',
        'blooms' => 'level',
        'dok' => 'level',
        'prerequisites' => 'concept_name',
        'misconceptions' => 'misconception',
        'realworld' => 'application',
        'pedagogy' => 'strategy',
        'objectives' => 'objective',
        'outcomes' => 'outcome',
        'blueprint' => 'recommended_question',
        'rubrics' => 'criterion',
        'relationships' => 'target_concept',
        'evidence' => 'source_text',
        'reasoning' => 'text',
    ];

    /**
     * Applies a teacher's decisions to the intelligence items. Approving clears the "requires review" flag (so the item is
     * stored); rejecting keeps the item visible but struck out and never stored; rewording alone does not approve it.
     * Supports editing any of the 18 sections and adding manual teacher entries to pending or existing sections.
     *
     * @param array<string,mixed> $intel a concept's `intelligence`
     * @param array<string,array<string,array<string,mixed>>> $edits section => ref => {decision, fields}
     * @return array<string,mixed>
     */
    public function applyDecisions(array $intel, array $edits): array
    {
        if ($edits === [] || !isset($intel['sections'])) {
            return $intel;
        }
        $conceptName = (string) ($intel['sections']['overview']['items'][0]['summary'] ?? '');
        foreach ($intel['sections'] as $k => &$s) {
            $by = (array) ($edits[$k] ?? []);
            if ($by === []) {
                continue;
            }
            $usedRefs = [];
            foreach ($s['items'] as &$i) {
                $ref = (string) ($i['ref'] ?? '');
                $d = $by[$ref] ?? null;
                if (!is_array($d)) {
                    continue;
                }
                $usedRefs[$ref] = true;
                $decision = $d['decision'] ?? null;
                foreach ((array) ($d['fields'] ?? []) as $f => $v) {
                    $existingVal = $i[$f] ?? null;
                    $canAssign = array_key_exists($f, $i)
                        ? ($existingVal === null || is_string($existingVal) || is_numeric($existingVal))
                        : in_array($f, self::EDITABLE, true);
                    if (in_array($f, self::EDITABLE, true) && is_string($v) && $v !== '' && $canAssign && $v !== (string) $existingVal) {
                        $i[$f] = $v;
                        $i['edited'] = true;
                    }
                }
                if ($decision === 'reject') {
                    $i['rejected'] = true;
                    $i['decision'] = 'reject';
                } elseif ($decision === 'approve') {
                    $i['decision'] = 'approve';
                    if (!empty($i['review'])) {
                        $i['review'] = false;
                        $i['provenance'] = 'teacher_approved';
                    }
                }
            }
            unset($i);

            foreach ($by as $ref => $d) {
                if (isset($usedRefs[(string) $ref]) || !is_array($d)) {
                    continue;
                }
                if (($d['decision'] ?? null) === 'reject' || ($d['decision'] ?? null) === 'reset') {
                    continue;
                }
                $fields = [];
                foreach ((array) ($d['fields'] ?? []) as $f => $v) {
                    if (in_array($f, self::EDITABLE, true) && is_string($v) && trim($v) !== '') {
                        $fields[$f] = trim($v);
                    }
                }
                if ($fields === []) {
                    continue;
                }
                $primary = self::MANUAL_PRIMARY_FIELD[$k] ?? 'text';
                if (!isset($fields[$primary]) && isset($fields['text'])) {
                    $fields[$primary] = $fields['text'];
                }
                if ($k === 'relationships' && !isset($fields['source_concept'])) {
                    $fields['source_concept'] = $conceptName !== '' ? $conceptName : 'Concept';
                }
                if ($k === 'reasoning' && !isset($fields['area'])) {
                    $fields['area'] = 'pedagogy';
                }
                $newRef = preg_match('/^[a-f0-9]{12}$/', (string) $ref) === 1
                    ? (string) $ref
                    : substr(sha1($k . '|manual|' . json_encode($fields)), 0, 12);
                $s['items'][] = $fields + [
                    'ref' => $newRef,
                    'provenance' => 'teacher_approved',
                    'decision' => 'approve',
                    'edited' => true,
                ];
                $s['status'] = $s['count'] > 0 ? $s['status'] : 'rule_derived';
                $s['source'] = ($s['source'] ?? 'none') === 'none' ? 'textbook' : $s['source'];
                $s['reason'] = null;
            }

            $active = array_values(array_filter($s['items'], static fn ($i) => empty($i['rejected'])));
            $s['count'] = count($active);
            $s['needs_review'] = $active !== [] && count(array_filter($active, static fn ($i) => !empty($i['review']))) === count($active);
            if ($active === []) {
                $s['reason'] = 'Every suggestion for this section was rejected by the reviewer.';
            }
        }
        unset($s);
        $intel['summary'] = $this->summarise($intel['sections']);

        return $intel;
    }

    /** @param array<string,array<string,mixed>> $sections @return array<string,int> */
    private function summarise(array $sections): array
    {
        $pop = $pend = $rev = $items = 0;
        foreach ($sections as $s) {
            if ($s['count'] > 0 && empty($s['needs_review'])) {
                $pop++;
                $items += $s['count'];
            } elseif ($s['count'] > 0) {
                $rev++;
            } else {
                $pend++;
            }
        }

        return ['total' => count($sections), 'populated' => $pop, 'pending' => $pend, 'needs_review' => $rev, 'items' => $items];
    }

    /** @return array<string,mixed> */
    private function done(string $status, string $source, array $items, ?string $note = null, bool $review = false): array
    {
        return ['status' => $status, 'source' => $source, 'count' => count($items), 'items' => $items, 'reason' => null, 'note' => $note, 'needs_review' => $review];
    }

    /** @return array<string,mixed> */
    private function pending(string $key): array
    {
        [$status, $reason] = self::PENDING[$key];

        return ['status' => $status, 'source' => 'none', 'count' => 0, 'items' => [], 'reason' => $reason, 'note' => null, 'needs_review' => false];
    }

    /** @return array<string,mixed> */
    private function missing(string $status, string $reason): array
    {
        return ['status' => $status, 'source' => 'none', 'count' => 0, 'items' => [], 'reason' => $reason, 'note' => null, 'needs_review' => false];
    }

    // ---------------------------------------------------------------- textbook text

    /** @param list<string> $sentences @return array<string,mixed> */
    private function overview(string $name, array $sentences, string $noText): array
    {
        if ($sentences === []) {
            return $this->missing('needs_manual', $noText);
        }
        $summary = '';
        foreach ($sentences as $s) {
            if (mb_strlen($summary) + mb_strlen($s) > 420 && $summary !== '') {
                break;
            }
            $summary .= ($summary === '' ? '' : ' ') . $s;
            if (mb_strlen($summary) >= 200) {
                break;
            }
        }
        $def = $this->definitionSentence($name, $sentences);

        return $this->done('extracted', 'textbook', [['summary' => P::clip($summary, 480), 'definition' => $def]], 'Opening sentences of the textbook passage under this heading.');
    }

    /** @param list<string> $sentences */
    private function definitionSentence(string $name, array $sentences): ?string
    {
        $key = P::key($name);
        foreach ($sentences as $s) {
            if (P::definition($s) !== null) {
                return P::clip($s, 400);
            }
            if ($key !== '' && preg_match('/^' . preg_quote($name, '/') . '\s+(?:is|are|means|refers? to)\b/iu', $s) === 1) {
                return P::clip($s, 400);
            }
        }

        return null;
    }

    /**
     * @param list<string> $sentences
     * @param list<array{term?:string,definition?:string,page?:int}> $keyTerms
     * @return array<string,mixed>
     */
    private function knowledge(string $name, array $sentences, string $noText, string $given = '', array $keyTerms = []): array
    {
        if ($sentences === [] && $given === '' && $keyTerms === []) {
            return $this->missing('needs_manual', $noText);
        }
        $items = [];
        $seen = [];
        if ($given !== '') {
            $seen[P::key($given)] = true;
            $items[] = ['knowledge' => P::clip($given, 400), 'statement' => P::clip($given, 400), 'kind' => 'definition', 'knowledge_type' => 'definition'];
        }
        $add = function (string $s, string $kind, array $extra = []) use (&$items, &$seen): void {
            $k = P::key($s);
            if ($k === '' || isset($seen[$k]) || count($items) >= 12) {
                return;
            }
            $seen[$k] = true;
            $items[] = $extra + ['knowledge' => P::clip($s, 400), 'statement' => P::clip($s, 400), 'kind' => $kind, 'knowledge_type' => $kind];
        };
        foreach ($sentences as $s) {
            if (P::definition($s) !== null || preg_match('/^' . preg_quote($name, '/') . '\s+(?:is|are|means|refers? to)\b/iu', $s) === 1) {
                $add($s, 'definition');
            } elseif (P::principle($s) !== null) {
                $add($s, 'principle');
            }
        }
        foreach ($keyTerms as $kt) {
            $term = trim((string) ($kt['term'] ?? ''));
            $def = trim((string) ($kt['definition'] ?? ''));
            if ($term !== '' && $def !== '') {
                $add($term . ': ' . $def, 'definition', ['term' => $term, 'page' => $kt['page'] ?? null, 'provenance' => 'textbook']);
            }
        }
        $procAdded = 0;
        foreach ($sentences as $s) {
            if ($procAdded >= 2) {
                break;
            }
            if (preg_match('/\b(?:because|therefore|leads?\s+to|results?\s+in|through\s+the\s+process|works?\s+by|formed\s+by|helps?\s+to\s+\w+)\b/iu', $s) === 1) {
                $before = count($items);
                $add($s, 'process');
                if (count($items) > $before) {
                    $procAdded++;
                }
            }
        }
        foreach ($sentences as $s) {
            if (preg_match('/\b(?:1[0-9]{3}|20[0-9]{2})\b|\d[\d,.]*\s?(?:%|per\s?cent|km|cm|mm|kg|mg|°\s?C|million|billion|crore|lakh|years?)\b/iu', $s) === 1) {
                $add($s, 'fact');
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'The text under this heading has no definition, principle, causal process, or dated/measured fact that a fixed rule can pick out; a teacher has to list the knowledge.');
        }

        return $this->done('rule_derived', 'textbook', $items, 'Sentences matching definition, principle, causal process, bound vocabulary, or dated/measured fact patterns.');
    }

    /** @param list<string> $sentences @param array<int,array<string,mixed>> $siblings @return array<string,mixed> */
    private function prerequisites(array $sentences, array $siblings, string $name, string $noText, array $earlier = [], string $text = ''): array
    {
        if ($sentences === []) {
            return $this->missing('needs_manual', $noText);
        }
        $items = [];
        // A concept printed earlier in the chapter that this text names is something the reader has already met.
        foreach ($earlier as $e) {
            if ($e !== '' && mb_strlen($e) >= 4 && P::key($e) !== P::key($name) && !str_contains(P::key($name), P::key($e)) && preg_match('/\b' . preg_quote($e, '/') . '\b/iu', $text) === 1) {
                $items[] = ['concept_name' => $e, 'prerequisite_type' => 'earlier_concept_named_in_text'];
            }
        }
        foreach ($sentences as $s) {
            if (preg_match('/\b(?:you\s+(?:have\s+)?(?:already\s+)?(?:learnt|learned|studied|read|seen|come across)|we\s+(?:have\s+)?(?:learnt|learned|studied|seen)|recall(?:\s+that)?|revise|(?:earlier|previous)\s+(?:class|chapter|grade|lesson)|in\s+class\s+\w+)\b/iu', $s) !== 1) {
                continue;
            }
            $label = P::clip($s, 200);
            $type = 'prior_knowledge_statement';
            foreach ($siblings as $sib) {
                $sn = (string) ($sib['name'] ?? '');
                if ($sn !== '' && P::key($sn) !== P::key($name) && mb_strlen($sn) >= 4 && preg_match('/\b' . preg_quote($sn, '/') . '\b/iu', $s) === 1) {
                    $label = $sn;
                    $type = 'named_in_textbook';
                    break;
                }
            }
            $items[] = ['concept_name' => $label, 'prerequisite_type' => $type];
            if (count($items) >= 6) {
                break;
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'The textbook text does not say what the learner must already know for this concept, so no prerequisite can be stated without guessing.');
        }

        return $this->done('extracted', 'textbook', $items, 'Sentences where the textbook refers back to earlier learning.');
    }

    /** @param list<string> $sentences @return array<string,mixed> */
    private function misconceptions(array $sentences, string $noText): array
    {
        if ($sentences === []) {
            return $this->missing('needs_manual', $noText);
        }
        $items = [];
        foreach ($sentences as $s) {
            if (preg_match('/\b(?:misconception|myth|wrongly|mistakenly|commonly\s+believed|popular\s+belief|many\s+people\s+(?:think|believe)|it\s+is\s+not\s+true|contrary\s+to|not\s+(?:always\s+)?correct)\b/iu', $s) === 1) {
                $items[] = ['misconception' => P::clip($s, 400)];
            }
            if (count($items) >= 5) {
                break;
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'The textbook does not state a misconception for this concept; deriving one would be a guess, so a teacher has to add it.');
        }

        return $this->done('extracted', 'textbook', $items, 'Sentences where the textbook itself names a misconception or myth.');
    }

    /** @param list<string> $sentences @return array<string,mixed> */
    private function realWorld(string $name, array $sentences, string $noText): array
    {
        if ($sentences === []) {
            return $this->missing('needs_manual', $noText);
        }
        $items = [];
        foreach ($sentences as $s) {
            if ($this->ctxd->isLabelText($s)) {
                continue; // figure or table labels folded into the paragraph are not an example
            }
            if (preg_match('/\b(?:for\s+example|for\s+instance|e\.g\.|such\s+as|in\s+(?:our\s+)?(?:everyday|daily|real)\s+life|used\s+(?:in|to|for)|applications?\s+of|can\s+be\s+seen\s+in|is\s+found\s+in|are\s+found\s+in)\b/iu', $s) === 1) {
                $items[] = ['application_type' => 'Textbook example', 'application' => $name, 'example' => P::clip($s, 400)];
            }
            if (count($items) >= 6) {
                break;
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'The text under this heading gives no example or application (no "for example", "such as", "used in" or similar), so none is stated.');
        }

        return $this->done('extracted', 'textbook', $items, 'Sentences where the textbook gives an example or use.');
    }

    /** @param list<string> $sentences @return array<string,mixed> */
    private function pedagogy(array $sentences, string $noText): array
    {
        if ($sentences === []) {
            return $this->missing('needs_manual', $noText);
        }
        $labels = ['activity' => 'Hands-on activity', 'experiment' => 'Hands-on activity', 'conduct' => 'Hands-on activity', 'perform' => 'Hands-on activity', 'collect' => 'Hands-on activity', 'draw' => 'Hands-on activity', 'measure' => 'Hands-on activity',
            'observe' => 'Observation', 'discuss' => 'Discussion', 'debate' => 'Discussion', 'think' => 'Reflection', 'imagine' => 'Reflection', 'reflect' => 'Reflection', 'try' => 'Hands-on activity', 'find' => 'Inquiry'];
        $items = [];
        foreach ($sentences as $s) {
            if (preg_match('/^(activity|experiment|conduct|perform|collect|draw|measure|observe|discuss|debate|think|imagine|reflect|try|find\s+out)\b/iu', $s, $m) === 1) {
                $w = mb_strtolower(preg_split('/[\s\'’]/u', $m[1])[0]);
                $items[] = ['strategy' => $labels[$w] ?? 'Activity', 'activity' => P::clip($s, 400)];
            }
            if (count($items) >= 5) {
                break;
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'No activity or task is written under this heading (activity boxes are kept out of the concept text), so no teaching method is stated.');
        }

        return $this->done('rule_derived', 'textbook', $items, 'Task sentences (activity, observe, discuss, think) found in the concept text.');
    }

    // ---------------------------------------------------------------- derived from the text and the outcome

    private const SKILL_OF_VERB = [
        'observe' => 'Observation', 'notice' => 'Observation', 'note' => 'Observation', 'draw' => 'Drawing and representation', 'sketch' => 'Drawing and representation',
        'label' => 'Drawing and representation', 'measure' => 'Measurement', 'collect' => 'Data collection', 'record' => 'Data collection', 'compare' => 'Comparison',
        'contrast' => 'Comparison', 'classify' => 'Classification', 'categorise' => 'Classification', 'categorize' => 'Classification', 'discuss' => 'Communication and discussion',
        'debate' => 'Communication and discussion', 'calculate' => 'Quantitative reasoning', 'compute' => 'Quantitative reasoning', 'analyse' => 'Analytical thinking',
        'analyze' => 'Analytical thinking', 'examine' => 'Analytical thinking', 'investigate' => 'Inquiry', 'explain' => 'Explaining', 'describe' => 'Explaining',
        'predict' => 'Prediction', 'design' => 'Planning and design', 'plan' => 'Planning and design', 'create' => 'Planning and design', 'evaluate' => 'Critical evaluation',
        'justify' => 'Critical evaluation', 'identify' => 'Identification', 'locate' => 'Map and location reading', 'list' => 'Recall', 'name' => 'Recall',
    ];

    private const DOK_OF_BLOOM = [
        'Remember' => ['1', 'Recall and reproduction'], 'Understand' => ['2', 'Skills and concepts'], 'Apply' => ['2', 'Skills and concepts'],
        'Analyze' => ['3', 'Strategic thinking'], 'Evaluate' => ['3', 'Strategic thinking'], 'Create' => ['4', 'Extended thinking'],
    ];

    private const ASSESSMENT_OF_BLOOM = [
        'Remember' => 'Objective question (recall)', 'Understand' => 'Short answer (explain in own words)', 'Apply' => 'Application question',
        'Analyze' => 'Analytical question', 'Evaluate' => 'Evaluative or source-based question', 'Create' => 'Project or design task',
    ];

    /**
     * Task sentences of the textbook text: those that start with an action verb ("Observe Fig. 1.3 ...", "Discuss ...").
     *
     * @param list<string> $sentences
     * @return list<array{verb:string,sentence:string}>
     */
    private function tasks(array $sentences): array
    {
        $out = [];
        foreach ($sentences as $s) {
            if (preg_match('/^(?:let\s+us\s+|please\s+)?([A-Za-z]+)\b/u', $s, $m) !== 1) {
                continue;
            }
            $v = mb_strtolower($m[1]);
            if (isset(self::SKILL_OF_VERB[$v]) || $this->bloomLevel($v) !== null) {
                // A statement such as "Name of the river is ..." is not a task: a task verb is followed by an object, not by is/are/was.
                if (preg_match('/^' . preg_quote($m[1], '/') . '\s+(?:of|is|are|was|were|has|have|had|can|will)\b/iu', $s) === 1) {
                    continue;
                }
                $out[] = ['verb' => $v, 'sentence' => $s];
            }
        }

        return $out;
    }

    /**
     * Bloom's levels the text itself supports: a task verb, a stated definition (recall), a stated cause (understanding).
     *
     * @param list<string> $sentences
     * @return list<array<string,mixed>>
     */
    private function bloomFromText(string $name, array $sentences, ?string $definition): array
    {
        $items = [];
        $add = function (string $level, string $basis) use (&$items): void {
            foreach ($items as $i) {
                if ($i['level'] === $level) {
                    return;
                }
            }
            $items[] = ['level' => $level, 'basis' => $basis];
        };
        foreach ($this->tasks($sentences) as $t) {
            $lv = $this->bloomLevel($t['verb']) ?? (in_array($t['verb'], ['observe', 'notice', 'note'], true) ? 'Understand' : null);
            if ($lv !== null) {
                $add($lv, 'Textbook task "' . P::clip($t['sentence'], 90) . '"');
            }
        }
        if (($definition !== null && $definition !== '') || $this->definitionSentence($name, $sentences) !== null) {
            $add('Remember', 'The textbook states a definition of ' . $name);
        }
        foreach ($sentences as $s) {
            if (preg_match('/\b(?:because|due\s+to|caused\s+by|as\s+a\s+result|therefore|leads?\s+to|results?\s+in|so\s+that)\b/iu', $s) === 1) {
                $add('Understand', 'The textbook explains a cause: "' . P::clip($s, 90) . '"');
                break;
            }
        }

        return $items;
    }


    /** @param array<string,mixed> $fromOutcome @param list<array{verb:string,sentence:string}> $tasks @return array<string,mixed> */
    private function abilities(array $fromOutcome, array $tasks): array
    {
        $items = $fromOutcome['count'] > 0 ? $fromOutcome['items'] : [];
        foreach (array_slice($tasks, 0, 4) as $t) {
            $items[] = ['ability' => P::clip($t['sentence'], 220), 'verb' => $t['verb'], 'description' => 'Textbook activity', 'knowledge_refs' => []];
        }
        if ($items === []) {
            return $fromOutcome['reason'] !== null && $fromOutcome['reason'] !== ''
                ? $this->missing('needs_manual', 'The text has no task for the learner (no sentence starting with an action verb) and no curriculum outcome is linked. ' . $fromOutcome['reason'])
                : $fromOutcome;
        }
        $fromText = count($items) > ($fromOutcome['count'] > 0 ? 1 : 0);

        return $this->done($fromText ? 'rule_derived' : $fromOutcome['status'], $fromText ? 'textbook' : $fromOutcome['source'], $items,
            'Abilities from the learner tasks written in the textbook text' . ($fromOutcome['count'] > 0 ? ' and from the linked curriculum outcome.' : '.'), $fromOutcome['count'] > 0 && !$fromText && !empty($fromOutcome['needs_review']));
    }

    /** @param list<array{verb:string,sentence:string}> $tasks @param array<string,mixed> $abilityFromOutcome @return array<string,mixed> */
    private function skills(array $tasks, array $abilityFromOutcome, string $noText): array
    {
        $items = [];
        $seen = [];
        foreach ($tasks as $t) {
            $skill = self::SKILL_OF_VERB[$t['verb']] ?? null;
            if ($skill !== null && !isset($seen[$skill])) {
                $seen[$skill] = true;
                $items[] = ['skill' => $skill, 'ability_refs' => [], 'basis' => 'Textbook task "' . P::clip($t['sentence'], 80) . '"'];
            }
        }
        $verb = $abilityFromOutcome['items'][0]['verb'] ?? null;
        $fromOutcome = false;
        if (is_string($verb) && isset(self::SKILL_OF_VERB[$verb]) && !isset($seen[self::SKILL_OF_VERB[$verb]]) && empty($abilityFromOutcome['needs_review'])) {
            $items[] = ['skill' => self::SKILL_OF_VERB[$verb], 'ability_refs' => [], 'basis' => 'Verb "' . $verb . '" of the linked curriculum outcome'];
            $fromOutcome = true;
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'No task verb (observe, draw, compare, discuss, ...) in the text and no linked outcome verb, so no skill is supported by the source.');
        }

        return $this->done('rule_derived', $fromOutcome && count($items) === 1 ? 'curriculum' : 'textbook', $items, 'Skill named by the action verb of a textbook task or of the linked outcome (fixed verb to skill list).');
    }

    /** @param array<string,mixed> $fromOutcome @param list<array<string,mixed>> $fromText @return array<string,mixed> */
    private function blooms(array $fromOutcome, array $fromText): array
    {
        $items = $fromOutcome['count'] > 0 ? $fromOutcome['items'] : [];
        $have = array_column($items, 'level');
        foreach ($fromText as $i) {
            if (!in_array($i['level'], $have, true)) {
                $items[] = $i;
                $have[] = $i['level'];
            }
        }
        if ($items === []) {
            return $fromOutcome;
        }
        $review = $fromOutcome['count'] > 0 && !empty($fromOutcome['needs_review']) && $fromText === [];

        return $this->done('rule_derived', $fromText !== [] ? 'textbook' : $fromOutcome['source'], $items,
            "Levels supported by the text (a task verb, a stated definition or cause) and by the verb of the linked outcome.", $review);
    }

    /** @param array<string,mixed> $blooms @return array<string,mixed> */
    private function dok(array $blooms): array
    {
        if ($blooms['count'] === 0) {
            return $this->missing('needs_manual', "No Bloom's level is supported by the text, and Depth of Knowledge is set from the highest supported level.");
        }
        $items = [];
        $seen = [];
        foreach ($blooms['items'] as $b) {
            // An item that carries its own depth (a derived comparison, an explanation) keeps it; the others follow the standard alignment.
            [$lvl, $desc] = isset($b['dok_level']) ? [(string) $b['dok_level'], (string) ($b['dok_description'] ?? '')] : (self::DOK_OF_BLOOM[$b['level']] ?? [null, null]);
            if ($lvl !== null && !isset($seen[$lvl])) {
                $seen[$lvl] = true;
                $items[] = ['level' => $lvl, 'description' => $desc, 'basis' => "Bloom's level " . $b['level'] . (isset($b['basis']) && $b['basis'] !== '' ? ': ' . $b['basis'] : '')];
            }
        }
        usort($items, static fn ($a, $b) => strcmp($a['level'], $b['level']));

        return $this->done('rule_derived', $blooms['source'], $items, "Depth of Knowledge set per item: each derived ability carries its own depth with the reason; textbook tasks follow the standard alignment (recall = 1, understand/apply = 2, analyse/evaluate = 3, create = 4).", !empty($blooms['needs_review']));
    }

    /** @param array<string,mixed> $outcomes @return array<string,mixed> */
    private function objectives(array $outcomes, string $noText = ''): array
    {
        if ($outcomes['count'] === 0) {
            return $this->missing('needs_manual', 'No curriculum outcome is linked and the text gave nothing to derive an objective from.');
        }

        return $this->done('curriculum_mapped', 'curriculum', array_map(static fn ($o) => ['objective' => $o['outcome'], 'code' => $o['code'] ?? null], $outcomes['items']),
            'The linked curriculum learning outcome, used as the objective.', !empty($outcomes['needs_review']));
    }

    /** @param array<string,mixed> $blooms @return array<string,mixed> */
    private function blueprint(array $blooms): array
    {
        if ($blooms['count'] === 0) {
            return $this->missing('needs_ai', "No Bloom's level is supported, so there is no cognitive coverage to build a blueprint from.");
        }
        $items = [];
        $diffOfDok = ['1' => 'Easy', '2' => 'Medium', '3' => 'Hard', '4' => 'Hard'];
        foreach ($blooms['items'] as $b) {
            [$dok] = self::DOK_OF_BLOOM[$b['level']] ?? ['-'];
            $items[] = ['assessment_type' => self::ASSESSMENT_OF_BLOOM[$b['level']] ?? 'Question', 'bloom_level' => $b['level'], 'dok_level' => $dok,
                'difficulty' => $diffOfDok[$dok] ?? null, 'marks' => null, 'recommended_question' => null];
        }

        return $this->done('rule_derived', $blooms['source'], $items, 'Assessment structure and cognitive coverage only. Marks and question wording are not set: writing questions needs a language model.', !empty($blooms['needs_review']));
    }

    // ---------------------------------------------------------------- curriculum

    /** @param array<string,mixed> $ctx @return array<string,array<string,mixed>> */
    private function outcomeSections(array $ctx): array
    {
        $none = function (string $why) {
            return $this->missing('needs_manual', $why);
        };
        $why = (string) ($ctx['curriculum_reason'] ?? '') !== '' ? (string) $ctx['curriculum_reason'] : 'No curriculum outcome or competency matched this concept strongly enough to link it.';
        $o = $ctx['outcome'] ?? null;
        if (!is_array($o) || empty($o['outcome']) || ($o['status'] ?? 'none') === 'none') {
            return ['abilities' => $none($why), 'competencies' => $none($why), 'outcomes' => $none($why), 'blooms' => $none($why)];
        }
        $out = $o['outcome'];
        $review = ($o['status'] ?? '') === 'suggested';
        $score = round((float) ($o['score'] ?? 0), 3);
        $desc = (string) $out['description'];
        $code = (string) $out['code'];
        $res = [];
        $note = $review ? 'Weak match: a suggestion for the teacher, not stored until confirmed.' : 'Linked by the curriculum outcome mapper (same rule that fills lms_concept_outcome).';

        if (($out['type'] ?? '') === 'learning_outcome') {
            $res['outcomes'] = $this->done('curriculum_mapped', 'curriculum', [['outcome' => $desc, 'code' => $code, 'match_score' => $score]], $note, $review);
            $verb = $this->leadingVerb($desc);
            $res['abilities'] = $verb === null
                ? $none("The linked outcome ($code) has no leading action verb, so no ability is stated.")
                : $this->done('curriculum_mapped', 'curriculum', [['ability' => $desc, 'verb' => $verb, 'description' => 'Curriculum outcome ' . $code, 'knowledge_refs' => []]], $note, $review);
            $level = $verb === null ? null : $this->bloomLevel($verb);
            $res['blooms'] = $level === null
                ? $none("The linked outcome's verb is not in the Bloom's taxonomy verb list, so no level is set.")
                : $this->done('rule_derived', 'curriculum', [['level' => $level, 'basis' => 'Verb "' . $verb . '" of outcome ' . $code]], 'Level from the action verb of the linked curriculum outcome.', $review);
            $comp = $out['competency_code'] ?? null;
            $cd = $comp !== null ? ($ctx['competencies'][$comp] ?? null) : null;
            $res['competencies'] = $cd === null
                ? $none('The linked outcome has no parent competency in this curriculum.')
                : $this->done('curriculum_mapped', 'curriculum', [['competency' => (string) $cd, 'code' => (string) $comp]], 'Parent competency of the linked outcome.', $review);
        } else {
            $res['competencies'] = $this->done('curriculum_mapped', 'curriculum', [['competency' => $desc, 'code' => $code, 'match_score' => $score]], $note, $review);
            $res['outcomes'] = $none("Only a competency ($code) matched; no learning outcome matched strongly enough to link.");
            $res['abilities'] = $none('No learning outcome is linked, so no ability can be taken from the curriculum.');
            $res['blooms'] = $none('No learning outcome is linked, so there is no action verb to read a level from.');
        }

        return $res;
    }

    private function leadingVerb(string $desc): ?string
    {
        $d = mb_strtolower(trim(P::norm($desc)));
        $d = (string) preg_replace('/^(?:the\s+)?(?:learner|student|child|students|learners)s?\s+(?:will\s+|can\s+|is\s+able\s+to\s+|are\s+able\s+to\s+)?/u', '', $d);
        if (preg_match_all('/[a-z]+/', $d, $m) < 1) {
            return null;
        }
        foreach (array_slice($m[0], 0, 4) as $w) {
            $base = $this->baseVerb($w);
            if ($this->bloomLevel($base) !== null) {
                return $base;
            }
        }

        return null;
    }

    private function baseVerb(string $w): string
    {
        foreach ([['ies', 'y'], ['ses', 's'], ['shes', 'sh'], ['ches', 'ch'], ['es', ''], ['s', '']] as [$suf, $rep]) {
            if (str_ends_with($w, $suf) && strlen($w) - strlen($suf) >= 3) {
                $cand = substr($w, 0, -strlen($suf)) . $rep;
                if ($this->bloomLevel($cand) !== null) {
                    return $cand;
                }
            }
        }
        if (str_ends_with($w, 'ses')) {
            return substr($w, 0, -1);
        }

        return $w;
    }

    private function bloomLevel(string $verb): ?string
    {
        foreach (self::BLOOM as $level => $verbs) {
            if (in_array($verb, $verbs, true)) {
                return $level;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- structure and evidence

    /** @param array<string,mixed> $ctx @return array<string,mixed> */
    private function relationships(string $name, string $text, array $ctx): array
    {
        $items = [];
        $topic = trim((string) ($ctx['topic'] ?? ''));
        if ($topic !== '') {
            $items[] = ['source_concept' => $name, 'target_concept' => $topic, 'relation_type' => 'part_of_topic'];
        }
        $prev = trim((string) ($ctx['previous'] ?? ''));
        if ($prev !== '') {
            $items[] = ['source_concept' => $name, 'target_concept' => $prev, 'relation_type' => 'follows_in_textbook'];
        }
        $key = P::key($name);
        foreach ((array) ($ctx['siblings'] ?? []) as $sib) {
            $sn = trim((string) ($sib['name'] ?? ''));
            if ($sn === '' || P::key($sn) === $key || mb_strlen($sn) < 4 || str_contains($key, P::key($sn)) || $text === '') {
                continue;
            }
            if (preg_match('/\b' . preg_quote($sn, '/') . '\b/iu', $text) === 1) {
                $items[] = ['source_concept' => $name, 'target_concept' => $sn, 'relation_type' => 'mentions'];
            }
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'The concept has no topic and no other concept of the chapter is named in its text.');
        }

        return $this->done('structure', 'textbook', array_slice($items, 0, 12), 'Topic membership and order from the textbook structure, plus other concepts of this chapter named in the text.');
    }

    /**
     * @param array<string,mixed> $concept
     * @param list<string> $sentences
     * @param list<int> $pages
     * @param list<int>|null $printed
     * @return array<string,mixed>
     */
    private function evidence(array $concept, array $sentences, array $pages, ?array $printed): array
    {
        $items = [];
        $heading = trim((string) ($concept['evidence'] ?? ''));
        $page = $concept['page'] ?? ($pages[0] ?? null);
        $printedFirst = $printed[0] ?? null;
        if ($heading !== '') {
            $items[] = ['source_type' => 'heading', 'source_text' => $heading, 'page' => $page, 'printed_page' => $printedFirst];
        }
        if ($sentences !== []) {
            $items[] = ['source_type' => 'passage', 'source_text' => P::clip(implode(' ', array_slice($sentences, 0, 4)), 600), 'page' => $page, 'printed_page' => $printedFirst, 'pages' => $pages, 'printed_pages' => $printed];
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'No heading text could be verified for this concept.');
        }

        return $this->done('extracted', 'textbook', $items, 'Heading and opening passage, verbatim, with page references.');
    }

    // ---------------------------------------------------------------- chapter level curriculum

    /**
     * Competencies and learning outcomes of the curriculum chapter this textbook chapter is mapped to that align with the
     * concept: the same informative word, or the same action verb as one of the concept's own abilities. Chapter level,
     * not concept specific, so every item is for the teacher to confirm and none is stored.
     *
     * @param array<string,mixed> $ctx
     * @param list<array<string,mixed>> $abilities
     * @param list<string> $sentences
     * @return array{competencies:list<array<string,mixed>>,outcomes:list<array<string,mixed>>}
     */
    private function chapterCurriculum(array $ctx, string $name, string $text, array $abilities, array $sentences): array
    {
        $none = ['competencies' => [], 'outcomes' => [], 'note' => null];
        $cur = $ctx['chapter_curriculum'] ?? null;
        if (!is_array($cur) || empty($cur['rows'])) {
            return $none;
        }
        // The concept's own domain-informative words only (excluding chapter-common stems and broad generic academic words).
        $genericStems = ['system', 'process', 'method', 'concept', 'region', 'peopl', 'india', 'indian', 'group', 'role', 'type', 'exampl', 'period', 'history', 'societi', 'societ', 'factor', 'featur', 'effect', 'chang', 'importanc', 'important', 'level', 'variou', 'various', 'life', 'world', 'human', 'social', 'econom', 'polit', 'cultur', 'study', 'develop', 'tradition', 'structur', 'understand', 'explain', 'describ'];
        $mine = $this->ctxd->stems($name . ' ' . $text);
        $n = max(1, count((array) ($ctx['concepts'] ?? [])));
        foreach (array_keys($mine) as $st) {
            if (in_array($st, $genericStems, true) || ($n >= 8 && (($ctx['df'][$st] ?? 0) / $n) >= 0.25)) {
                unset($mine[$st]);
            }
        }
        // The words of the concept's name, same filter: an outcome that carries them is about this concept, not just the chapter.
        $nameStems = array_intersect_key($mine, $this->ctxd->stems($name));
        $verbs = [];
        foreach ($abilities as $a) {
            $verbs[$a['verb']] = true;
        }
        foreach ($this->tasks($sentences) as $t) {
            $verbs[$t['verb']] = true;
        }
        $same = ['explain' => ['explain', 'describe'], 'describe' => ['describe', 'explain'], 'differentiate' => ['differentiate', 'compare', 'distinguish', 'contrast'], 'relate' => ['relate', 'link', 'connect']];
        $out = ['competencies' => [], 'outcomes' => [], 'note' => null];
        foreach ($cur['rows'] as $o) {
            $desc = (string) $o['description'];
            $shared = array_keys(array_intersect_key($mine, $this->ctxd->stems($desc)));
            $verb = $this->leadingVerb($desc);
            $verbHit = null;
            foreach ($verbs as $v => $_) {
                if ($verb !== null && in_array($verb, $same[$v] ?? [$v], true)) {
                    $verbHit = $v;
                    break;
                }
            }
            $nameOverlap = array_intersect($shared, array_keys($nameStems));
            // Require >= 2 domain-informative stems, OR a strong concept-name stem (>= 5 chars) paired with an aligned verb.
            $singleStrongNameHit = count($shared) === 1 && $nameOverlap !== [] && $verbHit !== null && mb_strlen((string) reset($nameOverlap)) >= 5;
            if (count($shared) < 2 && !$singleStrongNameHit) {
                continue;
            }
            $why = [];
            if ($shared !== []) {
                $why[] = 'shares the words ' . implode(', ', array_slice($shared, 0, 4));
            }
            if ($verbHit !== null) {
                $why[] = 'its verb "' . $verb . '" matches the concept\'s ' . $verbHit . ' ability';
            }
            // The same wording is stored once per row in some curricula; offer it once.
            $dupe = false;
            foreach (['competencies', 'outcomes'] as $k) {
                foreach ($out[$k] as $have) {
                    $dupe = $dupe || ($have['statement'] ?? $have['outcome'] ?? null) === $desc;
                }
            }
            if ($dupe) {
                continue;
            }
            // Strong evidence: the outcome shares a word of the concept's name and at least one more informative word, so the
            // concept is named or described by it. Weaker overlaps stay for a teacher to confirm.
            $strong = array_intersect($shared, array_keys($nameStems)) !== [] && count($shared) >= 2;
            $goal = $o['goal_code'] ?? null;
            $base = ['code' => (string) $o['code'], 'scope' => 'chapter', 'curricular_goal' => $goal !== null ? trim($goal . ': ' . P::clip((string) ($cur['goals'][$goal] ?? ''), 140), ' :') : null,
                'basis' => 'Belongs to the mapped curriculum chapter "' . ($cur['chapter'] ?? '') . '" and ' . implode(' and ', $why) . ($strong ? '; the outcome uses words of the concept name' : '; chapter level, not concept specific'),
                'provenance' => 'curriculum_mapped', 'review' => !$strong];
            $score = count($shared) + ($verbHit !== null ? 1 : 0);
            if (($o['type'] ?? '') === 'competency') {
                $out['competencies'][] = ['competency' => $desc, 'statement' => $desc, '_score' => $score] + $base;
            } elseif (($o['type'] ?? '') === 'learning_outcome') {
                $out['outcomes'][] = ['outcome' => $desc, '_score' => $score] + $base;
            }
        }
        // The best two of each, by how much of the concept's own wording the outcome shares.
        foreach (['competencies', 'outcomes'] as $k) {
            usort($out[$k], static fn ($a, $b) => $b['_score'] <=> $a['_score']);
            $out[$k] = array_map(static function ($i) {
                unset($i['_score']);

                return $i;
            }, array_slice($out[$k], 0, 2));
        }

        $nc = count(array_filter($cur['rows'], fn ($o) => ($o['type'] ?? '') === 'competency'));
        $nl = count($cur['rows']) - $nc;
        $out['note'] = 'The mapped curriculum chapter "' . ($cur['chapter'] ?? '') . '" has ' . $nc . ' competenc' . ($nc === 1 ? 'y' : 'ies') . ' and ' . $nl . ' learning outcome' . ($nl === 1 ? '' : 's')
            . '; none shares an informative word or an action verb with this concept, so none is offered.';

        return $out;
    }

    // ---------------------------------------------------------------- context merge helpers

    /**
     * Adds context items to a section. Items already there keep their label; the section's status stays that of its first
     * source, and a section whose items all need review is shown as "to confirm" and is never stored.
     *
     * @param array<string,mixed> $base
     * @param list<array<string,mixed>> $extra
     * @return array<string,mixed>
     */
    private function combine(array $base, array $extra, string $note = ''): array
    {
        if ($extra === []) {
            return $base;
        }
        $items = $base['count'] > 0 ? $base['items'] : [];
        if ($base['count'] > 0 && !empty($base['needs_review'])) {
            $items = array_map(static fn ($i) => $i + ['review' => true], $items);
        }
        $seen = [];
        foreach ($items as $i) {
            $seen[$this->sig($i)] = true;
        }
        $added = 0;
        foreach ($extra as $e) {
            $k = $this->sig($e);
            if ($k === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $items[] = $e;
            $added++;
        }
        if ($added === 0) {
            return $base;
        }
        $allRelated = $base['count'] === 0 && count(array_unique(array_column($extra, 'provenance'))) === 1 && ($extra[0]['provenance'] ?? '') === 'related_mapped';
        $status = $base['count'] > 0 ? $base['status'] : ($allRelated ? 'related_mapped' : 'rule_derived');
        $reviewOnly = $items !== [] && count(array_filter($items, static fn ($i) => !empty($i['review']))) === count($items);

        return ['status' => $status, 'source' => $base['count'] > 0 ? $base['source'] : 'textbook', 'count' => count($items), 'items' => array_values($items), 'reason' => null,
            'note' => trim(($base['note'] ?? '') . ' ' . $note), 'needs_review' => $reviewOnly];
    }

    /** @param array<string,mixed> $item */
    private function sig(array $item): string
    {
        $parts = [];
        foreach ($item as $k => $v) {
            if (is_string($v) && !in_array($k, ['basis', 'provenance', 'source_text', 'from_concept'], true)) {
                $parts[] = mb_strtolower(P::key($v));
            }
        }

        return implode('|', $parts);
    }

    /**
     * Sentences of other concepts that name this concept, filtered by a cue, as related-concept items.
     *
     * @param list<array<string,mixed>> $mentions
     * @param array<string,mixed> $extra
     * @return list<array<string,mixed>>
     */
    private function fromMentions(array $mentions, string $field, callable $cue, string $kind, array $extra = [], int $max = 3): array
    {
        $out = [];
        foreach ($mentions as $m) {
            if (!$cue((string) $m['sentence'])) {
                continue;
            }
            $out[] = $extra + [$field => P::clip((string) $m['sentence'], 400), 'from_concept' => (string) $m['from'], 'page' => $m['page'], 'printed_page' => $m['printed_page'],
                'basis' => 'Sentence of "' . $m['from'] . '" that names this concept', 'provenance' => 'related_mapped'];
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * Structure rows only for Bloom's levels no derived question covers, so a level is never listed twice.
     *
     * @param array<string,mixed> $structure
     * @param list<array<string,mixed>> $derived
     * @return array<string,mixed>
     */
    private function blueprintFrom(array $structure, array $derived): array
    {
        if ($derived === []) {
            return $structure;
        }
        $items = $derived;
        $have = array_column($derived, 'bloom_level');
        foreach ($structure['items'] as $i) {
            if (!in_array($i['bloom_level'] ?? '', $have, true)) {
                $items[] = $i;
            }
        }

        return $this->done('rule_derived', 'textbook', $items, 'Questions built from the concept\'s own definition, cause and peers; marks are left for the teacher. Difficulty follows the depth-of-knowledge level (1 easy, 2 medium, 3 hard).');
    }

    /**
     * A section the concept's own text, the chapter context and the curriculum all left empty may still exist in the
     * Concept Intelligence record the existing generator wrote for this concept; that is shown, labelled as such.
     *
     * @param array<string,array<string,mixed>> $S
     * @param array<string,mixed> $ctx
     * @return array<string,array<string,mixed>>
     */
    private function fromExistingSystem(array $S, array $ctx, string $name): array
    {
        $entry = $ctx['existing'] ?? null;
        if (!is_array($entry)) {
            return $S;
        }
        foreach (self::BLOB_KEY as $k => $blobKey) {
            if (in_array($k, ['overview', 'evidence', 'reasoning', 'relationships'], true) || ($S[$k]['count'] ?? 0) > 0) {
                continue;
            }
            $v = $entry[$blobKey] ?? null;
            if (!is_array($v) || $v === []) {
                continue;
            }
            $items = array_is_list($v) ? $v : [$v];
            $items = array_map(static fn ($i) => (is_array($i) ? $i : ['summary' => (string) $i]) + ['provenance' => 'existing_system'], array_slice($items, 0, 8));
            $S[$k] = ['status' => 'existing_system', 'source' => 'system', 'count' => count($items), 'items' => $items, 'reason' => null,
                'note' => 'Already stored in Concept Intelligence for this concept by the existing generator; shown as is and never overwritten.', 'needs_review' => false];
        }

        return $S;
    }

    /**
     * The "AI Reasoning" section, honestly: no AI ran. This is the trace of the fixed rules that produced the derived
     * sections of this concept - which text cue, peer or curriculum row led to which item, and why each Bloom's and
     * Depth of Knowledge level was set. It is stored under the same four reasoning keys the screen already reads, each text
     * opening with a marker that no language model was used.
     *
     * @param array<string,array<string,mixed>> $S
     * @param array<string,mixed> $d
     * @return array<string,mixed>
     */
    private function trace(array $S, array $d): array
    {
        $mark = '[Rule-based trace. No AI model was used.] ';
        $items = [];
        $say = function (string $area, string $text) use (&$items, $mark): void {
            $items[] = ['area' => $area, 'text' => $mark . $text, 'provenance' => 'rule_derived'];
        };
        $lv = [];
        foreach ($d['abilities'] as $a) {
            $lv[] = $a['ability'] . ' -> ' . $a['bloom'] . ', depth ' . $a['dok'] . ' (' . $a['level_basis'] . ')';
        }
        if ($lv !== []) {
            $say('cognitive', "Each derived ability was rated on its own: " . implode('; ', $lv) . '.');
        }
        $cues = [];
        if ($d['peers'] !== []) {
            $cues[] = count($d['peers']) . ' peer concept(s) with their own statements (' . implode(', ', array_slice(array_column($d['peers'], 'name'), 0, 3)) . ') led to a comparison activity';
        }
        if ($d['process'] !== null) {
            $cues[] = 'a stated cause or process led to a sequence activity';
        }
        if ($cues !== []) {
            $say('pedagogy', implode('; ', $cues) . '.');
        }
        $qs = array_filter($S['blueprint']['items'] ?? [], static fn ($i) => !empty($i['recommended_question']));
        if ($qs !== []) {
            $say('assessment', count($qs) . ' question(s) were filled from the same cues; each names the text it rests on (answer basis) and its own Bloom\'s and depth level. Marks are left to the teacher.');
        }
        if (($S['rubrics']['count'] ?? 0) > 0) {
            $say('rubrics', 'One rubric per question: textbook words from the concept\'s own sentences, the objective the question tests and four fixed levels. It is for the teacher to confirm.');
        }
        if ($items === []) {
            return $this->missing('needs_manual', 'No peer, stated cause or definition was found, so no derivation ran and there is no trace to show.');
        }

        return $this->done('rule_derived', 'textbook', $items, 'Not AI reasoning: a record of the fixed rules that ran for this concept. A language-model rationale is not produced offline.');
    }

    /**
     * Labels every item with where it came from, and makes a pending reason say what was searched.
     *
     * @param array<string,array<string,mixed>> $S
     * @return array<string,array<string,mixed>>
     */
    private function finish(array $S, int $mentionCount, bool $latin): array
    {
        $byStatus = ['extracted' => 'extracted', 'structure' => 'extracted', 'curriculum_mapped' => 'curriculum_mapped', 'rule_derived' => 'rule_derived', 'related_mapped' => 'related_mapped', 'existing_system' => 'existing_system'];
        foreach ($S as $k => &$s) {
            if ($s['count'] > 0) {
                $p = $byStatus[$s['status']] ?? 'rule_derived';
                foreach ($s['items'] as &$i) {
                    // A stable id from the item's own wording, so a teacher's decision on it survives a rebuild.
                    $i['ref'] = substr(sha1($k . '|' . $this->sig($i)), 0, 12);
                    $i['provenance'] = $i['provenance'] ?? $p;
                    if (!empty($s['needs_review'])) {
                        $i['review'] = true;
                    }
                }
                unset($i);
            } elseif (!in_array($k, ['rubrics', 'reasoning', 'competencies', 'outcomes'], true) && $s['reason']) {
                $s['reason'] .= ' Searched: the concept\'s own text, its topic and the rest of the chapter (' . $mentionCount . ' other sentence' . ($mentionCount === 1 ? '' : 's') . ' name it)' . ($latin ? '.' : '; wording cues were skipped for this script.');
            }
        }

        return $S;
    }
}
