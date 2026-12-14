<?php

namespace App\Services\VideoGeneration;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\ExtractsJson;
use RuntimeException;

/**
 * Writes the scene plan for ONE chapter video, for any standard, subject or chapter, from the chapter's own stored sources.
 *
 *   1. BRIEF     ChapterBrief: concepts in textbook order with their evidence, examples, misconceptions; curriculum outcomes; the
 *                reading level of the standard.
 *   2. OUTLINE   Concepts are GROUPED into scenes (a scene teaches 1-4 related concepts; each concept is taught once). The number of
 *                scenes follows the chapter's size and difficulty, not a fixed minute count, so nothing is padded.
 *   3. SCENES    Each scene is written with its narration split in sentences, textbook references, a visual chosen from the template
 *                catalogue (config/video_visuals.php) with an animation sequence tied to its sentences, on-screen text and voice direction.
 *   4. VALIDATE  PlanValidator checks duplicates, coverage, grounding, order, reading level and the visual plan.
 *   5. REPAIR    The scenes with errors go back to the model with the exact problems, up to two rounds; what cannot be fixed is kept in
 *                the plan's validation report for the teacher instead of being hidden.
 *
 * Nothing in this class names a chapter, subject or standard.
 */
class PlanGenerator
{
    use ExtractsJson;

    /** On-screen layouts the current frame renderer can draw (a template falls back to one of these until its own animation exists). */
    public const LAYOUTS = ['title', 'bullets', 'flow', 'summary'];

    private const CHUNK = 3;
    private const REPAIR_ROUNDS = 2;
    /** Extra repair rounds allowed after REPAIR_ROUNDS, each only while the previous round still reduced the number of errors (a converging plan, never a loop). */
    private const EXTRA_REPAIR_ROUNDS = 2;
    /** Times a group of scenes is asked for before a missing scene fails the run (whole group, the missing ones, then one by one). */
    private const AUTHOR_ATTEMPTS = 3;
    /** Bumped when the prompts change meaning, so a checkpoint written by older prompts is not reused as if it were current. */
    private const PROMPT_VERSION = 3;
    /** A scene's narration is capped here: the teacher edit endpoint accepts 2500 characters, and a longer scene is better split. */
    private const MAX_NARRATION_WORDS = 330;

    public function __construct(
        private readonly Completer $completer,
        private readonly SourceLoader $loader,
        private readonly ChapterBrief $brief = new ChapterBrief(),
        private readonly PlanValidator $validator = new PlanValidator(),
        private readonly VisualEngineV2 $v2 = new VisualEngineV2(),
    ) {
    }

    /** Drawing modes of the visual engine v2 for the run in progress; null = the legacy template catalogue. Set by generate() and sample(). */
    private ?array $v2Modes = null;

    /**
     * @param array<string,mixed> $chapter  SourceLoader::chapter()
     * @param array<string,mixed> $config   the validated VideoGenerationConfig
     * @param null|callable(int,string):void $progress
     * @return array<string,mixed> the plan
     */
    public function generate(array $chapter, array $config, ?callable $progress = null, ?PlanCheckpoint $checkpoint = null): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        $this->useEngine($config);
        $progress(5, 'Reading the chapter sources');
        $brief = $this->brief->build($chapter, $this->loader->load($chapter));
        if ($brief['concepts'] === [] && trim($brief['textbook']) === '') {
            throw new RuntimeException('This chapter has no textbook text or concepts to build a video from.');
        }

        // Complete coverage first: a chapter that cannot be covered within the scene limit is reported now, before any model call, never trimmed.
        $range = $this->sceneRange($brief, $config);
        $limit = (int) config('video_generation.max_scenes', 40);
        if ($range['minimum'] > $limit) {
            throw new RuntimeException('This chapter has ' . count($brief['concepts']) . ' concepts and needs at least ' . $range['minimum'] . ' scenes to teach all of them, but the limit is ' . $limit . ' scenes. Raise the scene limit (video_generation.max_scenes) or split the chapter; nothing was dropped.');
        }
        $brief['expected_checks'] = $range['checks'];

        $progress(10, 'Grouping concepts into scenes');
        $this->stage('outline');
        // Resume: an outline and authored chunks saved by an earlier run of THIS chapter and configuration are reused, not paid for again.
        // The concepts' text is part of the signature: an edited concept or a new prompt version must not resume an older outline.
        $signature = md5(json_encode([self::PROMPT_VERSION, $this->codeFingerprint(), $chapter['id'] ?? null, $config, array_map(fn ($c) => [$c['id'], $c['name'], $c['definition'], $c['difficulty']], $brief['concepts'])]));
        $saved = $checkpoint?->load($signature) ?? ['outline' => null, 'scenes' => []];
        $outline = $saved['outline'] ?? $this->orderedOutline($brief, $config);
        if ($saved['outline'] === null) {
            $checkpoint?->save($signature, $outline, []);
        }

        $scenes = [];
        $chunks = array_chunk($outline['scenes'], self::CHUNK);
        foreach ($chunks as $i => $chunk) {
            if (count($saved['scenes']) >= count($scenes) + count($chunk)) {
                foreach (array_slice($saved['scenes'], count($scenes), count($chunk)) as $kept) {
                    $scenes[] = $kept;
                }

                continue;
            }
            $this->stage('author');
            $progress(15 + (int) round(55 * $i / max(1, count($chunks))), 'Writing scenes ' . (count($scenes) + 1) . '-' . (count($scenes) + count($chunk)));
            foreach ($this->author($brief, $config, $outline, $chunk, count($scenes), $scenes) as $scene) {
                $scenes[] = $scene;
            }
            $checkpoint?->save($signature, $outline, $scenes);
        }
        $plan = ['title' => $outline['title'], 'summary' => $outline['summary'], 'scenes' => $scenes];
        // A retry after a failed repair round continues from the repaired scenes instead of repairing the same problems again.
        $startRound = 1;
        if (($saved['repaired'] ?? null) !== null) {
            $plan['scenes'] = $saved['repaired']['scenes'];
            $startRound = $saved['repaired']['round'] + 1;
        }

        return $this->settle($brief, $config, $plan, $startRound, $progress, $checkpoint, $signature, $outline, $scenes, count($saved['scenes'] ?? []));
    }

    /**
     * A stored plan checked again against today's rules, keeping every scene that passes: only the scenes with errors go back to the model
     * (the same repair rounds and fact check a new plan gets). Used when the rules or the visual engine improved after the plan was written,
     * so a good plan is never thrown away and paid for twice.
     *
     * @param array<string,mixed> $chapter SourceLoader::chapter()
     * @param array<string,mixed> $config
     * @param array<string,mixed> $plan    a stored plan (title, summary, scenes)
     * @param null|callable(int,string):void $progress
     * @return array<string,mixed> the plan, with its validation report rebuilt
     */
    public function revise(array $chapter, array $config, array $plan, ?callable $progress = null): array
    {
        $progress ??= static fn (int $p, string $s) => null;
        $this->useEngine($config);
        $progress(5, 'Reading the chapter sources');
        $brief = $this->brief->build($chapter, $this->loader->load($chapter));
        $brief['expected_checks'] = $this->sceneRange($brief, $config)['checks'];
        $kept = ['title' => (string) ($plan['title'] ?? ''), 'summary' => (string) ($plan['summary'] ?? ''), 'scenes' => array_values((array) ($plan['scenes'] ?? []))];

        return $this->settle($brief, $config, $kept, 1, $progress, null, '', [], [], 0);
    }

    /**
     * Everything after the scenes are written: validate, repair only the scenes with errors, check the facts, and build the validation report.
     *
     * @param array<string,mixed> $plan {title, summary, scenes}
     * @return array<string,mixed>
     */
    private function settle(array $brief, array $config, array $plan, int $startRound, callable $progress, ?PlanCheckpoint $checkpoint, string $signature, array $outline, array $scenes, int $resumedScenes): array
    {
        $history = [];
        $check = $this->validator->validate($plan, $brief, $this->v2Modes);
        // A scene with no textbook quote often just needs the sentence it restates: found locally, verbatim, with no model call.
        $ungrounded = array_values(array_unique(array_column(array_filter($check['issues'], fn ($i) => ($i['code'] ?? '') === 'ungrounded_scene'), 'scene')));
        $localGrounded = [];
        if ($ungrounded !== []) {
            [$plan['scenes'], $localGrounded] = LocalGrounding::attach($plan['scenes'], $ungrounded, $brief);
            if ($localGrounded !== []) {
                $check = $this->validator->validate($plan, $brief, $this->v2Modes);
            }
        }
        $history[] = ['round' => 0, 'errors' => $check['report']['errors'], 'warnings' => $check['report']['warnings'], 'local_grounded' => count($localGrounded)];
        for ($round = $startRound; $round <= self::REPAIR_ROUNDS + self::EXTRA_REPAIR_ROUNDS; $round++) {
            if ($round > self::REPAIR_ROUNDS) {
                $last = (int) ($history[count($history) - 1]['errors'] ?? 0);
                $before = (int) ($history[count($history) - 2]['errors'] ?? $last);
                if ($last >= $before) {
                    break;
                }
            }
            // A plan over the scene limit is reported to the teacher, never 'repaired' by asking the model to drop or merge content.
            $errors = array_values(array_filter($check['issues'], fn ($i) => $i['severity'] === 'error' && ($i['code'] ?? '') !== 'too_many_scenes'));
            // Teaching-quality findings (a slide-like cue, a scene that sits still while narrated, a label never spoken) are sent back once, with the errors.
            if ($round === $startRound) {
                $errors = array_merge($errors, array_values(array_filter($check['issues'], fn ($i) => in_array($i['code'] ?? '', ['weak_animation', 'sparse_animation', 'unspoken_label', 'bad_item'], true))));
            }
            if ($errors === []) {
                break;
            }
            $progress(72 + $round * 8, "Checking and fixing the plan (round {$round})");
            $plan = $this->repair($brief, $config, $plan, $errors, 'repair');
            $checkpoint?->save($signature, $outline, $scenes, ['round' => $round, 'scenes' => $plan['scenes']]);
            $check = $this->validator->validate($plan, $brief, $this->v2Modes);
            $history[] = ['round' => $round, 'errors' => $check['report']['errors'], 'warnings' => $check['report']['warnings']];
        }

        // A repair cannot move a scene: when the order itself breaks the textbook's, whole topics are put back in order (nothing is rewritten).
        $orderOf = [];
        foreach ($brief['concepts'] as $idx => $c) {
            $orderOf[$c['id']] = $idx;
        }
        $revisiting = (array) config('video_visuals.revisiting');
        [$plan['scenes'], $moved] = SceneOrder::byTextbook($plan['scenes'], $orderOf, fn (array $s) => in_array($s['visual']['template'] ?? '', $revisiting, true) || VisualEngineV2::isRevisiting($s));
        if ($moved !== []) {
            $history[] = ['round' => 'order', 'errors' => 0, 'warnings' => 0, 'moved' => $moved];
        }
        $plan['scenes'] = $this->renumber($plan['scenes']);
        $check = $this->validator->validate($plan, $brief, $this->v2Modes);

        // Facts: what the narration claims is checked against the textbook itself. A claim the textbook does not support goes back for ONE
        // repair; whatever is still unsupported stays in the report for the teacher.
        $progress(88, 'Checking the facts against the textbook');
        $verifier = new FactVerifier($this->completer, $this->brief);
        $this->stage('fact_check');
        $verification = $verifier->verify($plan, $brief);
        $claimIssues = $verifier->issues($verification);
        if ($claimIssues !== []) {
            $progress(92, 'Fixing claims the textbook does not support');
            $plan = $this->repair($brief, $config, $plan, $claimIssues, 'claim_repair');
            $plan['scenes'] = $this->renumber($plan['scenes']);
            $check = $this->validator->validate($plan, $brief, $this->v2Modes);
            $this->stage('fact_check');
            $verification = $verifier->verify($plan, $brief);
            $history[] = ['round' => 'facts', 'errors' => count($claimIssues), 'warnings' => 0];
        }
        $progress(96, 'Final check');

        $plan['curriculum'] = ['name' => $brief['curriculum']['name'], 'outcome_count' => count(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') !== 'other')), 'document_used' => $brief['curriculum']['excerpt'] !== ''];
        $plan['concepts'] = array_column(array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name']], $brief['concepts']), 'name', 'id');
        $plan['outcomes'] = array_column(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') !== 'other'), 'text', 'code');
        $plan['level'] = ['grade' => $brief['grade'], 'avg_sentence_words' => $brief['level']['avg_sentence_words']];
        // Errors left after every repair round, and claims the textbook still does not support, cannot be approved: the teacher regenerates.
        $blocking = array_merge(PlanValidator::critical($check['issues']), $verifier->issues($verification));
        $plan['validation'] = [
            'report' => $check['report'],
            'blocking' => $blocking,
            'can_approve' => $blocking === [],
            // Errors left after the repair rounds, and every warning: the teacher sees them next to the plan.
            'issues' => array_values(array_filter($check['issues'], fn ($i) => $i['severity'] !== 'info')),
            'rounds' => $history,
        ];
        $plan['verification'] = $verification;
        $usage = method_exists($this->completer, 'usage') ? $this->completer->usage()?->summary() : null;
        if ($usage !== null) {
            // Key ids and counts only, never a key. Stored with the plan and logged so the cost of a run can be compared with another.
            $plan['usage'] = $usage + ['resumed_scenes' => $resumedScenes, 'local_grounded_scenes' => count($localGrounded)];
            \Illuminate\Support\Facades\Log::info('Video plan generated', ['usage' => $plan['usage']]);
        }

        return $this->withTimings($plan);
    }

    /** A change to the prompts or to the rules that judge a plan must never resume an outline written under the old ones. */
    private function codeFingerprint(): string
    {
        return md5((string) @md5_file(__FILE__) . (string) @md5_file(__DIR__ . '/PlanValidator.php') . (string) @md5_file(__DIR__ . '/FactVerifier.php'));
    }

    /**
     * A few explicit scenes of a chapter, written and checked like the real thing (no outline call, no repair rounds): used to produce a short
     * review sample before a whole chapter is generated. Each outline scene is {title, role, concept_ids, outcome_codes, revisits}.
     *
     * @param array<string,mixed> $chapter SourceLoader::chapter()
     * @param array<string,mixed> $config
     * @param list<array<string,mixed>> $outlineScenes
     * @return array{scenes:list<array<string,mixed>>,brief:array<string,mixed>,issues:list<array<string,mixed>>}
     */
    public function sample(array $chapter, array $config, array $outlineScenes, string $title = 'Sample'): array
    {
        $this->useEngine($config);
        $brief = $this->brief->build($chapter, $this->loader->load($chapter));
        $outline = ['title' => $title, 'summary' => '', 'scenes' => array_values(array_map(fn ($s) => $s + ['template' => $this->v2Modes !== null ? VisualEngineV2::TEMPLATE : '', 'outcome_codes' => [], 'concept_ids' => [], 'revisits' => []], $outlineScenes))];
        $this->stage('author');
        $plan = ['title' => $title, 'summary' => '', 'scenes' => $this->author($brief, $config, $outline, $outline['scenes'], 0)];
        // The same checks and corrections a real plan gets (two repair rounds), so the sample shows what the pipeline really produces.
        $check = $this->validator->validate($plan, $brief, $this->v2Modes);
        // A scene with no textbook quote usually just needs the sentence it restates: found locally, as in a full plan.
        $ungrounded = array_values(array_unique(array_column(array_filter($check['issues'], fn ($i) => ($i['code'] ?? '') === 'ungrounded_scene'), 'scene')));
        if ($ungrounded !== []) {
            [$plan['scenes']] = LocalGrounding::attach($plan['scenes'], $ungrounded, $brief);
            $check = $this->validator->validate($plan, $brief, $this->v2Modes);
        }
        for ($round = 1; $round <= self::REPAIR_ROUNDS; $round++) {
            $errors = array_values(array_filter($check['issues'], fn ($i) => $i['severity'] === 'error' && !in_array($i['code'] ?? '', ['missing_concept', 'missing_outcome', 'sequence', 'timing'], true)));
            if ($errors === []) {
                break;
            }
            $plan = $this->repair($brief, $config, $plan, $errors, 'repair');
            $check = $this->validator->validate($plan, $brief, $this->v2Modes);
        }
        $plan['scenes'] = $this->renumber($plan['scenes']);

        return ['scenes' => $plan['scenes'], 'brief' => $brief, 'issues' => $check['issues']];
    }

    /** Switches this run to the visual engine v2 when the flag is on and the project's style is a v2 style. Refuses early when the engine is not deployed. */
    private function useEngine(array $config): void
    {
        $this->v2Modes = VisualEngineV2::active($config) ? VisualEngineV2::modes($config) : null;
        if ($this->v2Modes !== null && !$this->v2->available()) {
            throw new RuntimeException('The visual engine v2 is enabled but its planner files are not deployed on this server.');
        }
    }

    /**
     * Concepts per scene for this chapter and these choices: harder chapters and 'detailed' get fewer concepts per scene (more time on
     * each), easier chapters, 'concise' and quick revision get more. The scene count and length FOLLOW from it.
     *
     * @return array{target:int,min:int,max:int,per_scene:float,checks:int,minimum:int}
     */
    public function sceneRange(array $brief, array $config): array
    {
        $n = max(1, count($brief['concepts']));
        $weights = ['easy' => 1, 'medium' => 2, 'moderate' => 2, 'hard' => 3, 'difficult' => 3];
        $sum = 0;
        $seen = 0;
        foreach ($brief['concepts'] as $c) {
            $w = $weights[strtolower($c['difficulty'])] ?? null;
            if ($w !== null) {
                $sum += $w;
                $seen++;
            }
        }
        $avg = $seen ? $sum / $seen : 2.0;
        $per = match ($config['durationMode'] ?? 'auto') {
            'concise' => 3.4,
            'standard' => 2.3,
            'detailed' => 1.5,
            default => max(1.8, 2.8 - 0.5 * ($avg - 1)),
        };
        $per = match ($config['videoType'] ?? 'full_chapter') {
            'quick_revision' => max($per, 3.6),
            'concept_deep_dive' => min($per, 1.4),
            default => $per,
        };
        $target = (int) ceil($n / $per) + 2; // + opening and recap
        $max = (int) config('video_generation.max_scenes', 40);

        // Knowledge checks follow the chapter: about one per five or six teaching scenes, more for hard chapters, deep dives and 'detailed',
        // fewer for quick revision and 'concise', never more than half the teaching scenes and none for a very short video.
        $teaching = max(1, $target - 2);
        $checks = (int) round($teaching / 5.5);
        if ($avg >= 2.5 && $teaching >= 4) {
            $checks++;
        }
        $checks += match ($config['videoType'] ?? 'full_chapter') {
            'quick_revision' => -1,
            'concept_deep_dive' => $teaching >= 3 ? 1 : 0,
            default => 0,
        } + match ($config['durationMode'] ?? 'auto') {
            'concise' => -1,
            'detailed' => $teaching >= 4 ? 1 : 0,
            default => 0,
        };
        // Every major topic cluster and every group of chapter outcomes deserves a check of its own, so a chapter with many topics or outcomes is assessed more often.
        $required = count(array_filter((array) ($brief['outcomes'] ?? []), fn ($o) => ($o['relevance'] ?? 'relevant') === 'relevant'));
        $checks = max($checks, min((int) ceil(count((array) ($brief['topics'] ?? [])) / 3), (int) ceil($teaching / 4)), $required >= 4 ? min((int) ceil($required / 3), (int) ceil($teaching / 4)) : 0);
        $checks = max(0, min($checks, intdiv($teaching, 2)));
        // The fewest scenes that can teach every concept when each scene carries at most three of them (plus opening and recap).
        $minimum = (int) ceil($n / 3) + 2;

        return ['target' => min($max, $target), 'min' => max(3, min($max, (int) floor($target * 0.8))), 'max' => min($max, (int) ceil($target * 1.25)), 'per_scene' => round($per, 1), 'checks' => $checks, 'minimum' => $minimum];
    }

    // ------------------------------------------------------------------------------------------------------------------------------

    /** The experimental 3D style plans exactly like the cinematic style; only its renderer differs (config video_generation.cinematic_3d). */
    private static function isCinematicStyle(array $config): bool
    {
        return in_array($config['visualStyle'] ?? '', ['cinematic_video_explanation', 'cinematic_3d_experimental'], true);
    }

    private function system(array $brief, array $config): string
    {
        $tone = ['dynamic' => 'warm, lively, encouraging Indian classroom teacher who explains things like a mentor talking to one curious student', 'calm_clear' => 'calm, clear, patient and unhurried Indian teacher', 'storytelling' => 'warm storyteller connecting every idea to everyday Indian life'][$config['narrationTone'] ?? 'dynamic'] ?? 'natural, warm teacher';
        $cinematic = self::isCinematicStyle($config);
        $examples = $cinematic
            ? 'Use only examples found in the selected chapter sources; do not add outside examples as facts.'
            : (($config['realLifeExamplesEnabled'] ?? true)
            ? 'Bring the textbook examples and activities to life, plus familiar everyday Indian examples used only as analogies to make an idea click: an outside example never introduces a new fact, number or term.'
            : 'Stick to the examples inside the textbook itself and walk through them step by step.');
        $visual = [
            'animated_visual_explanation' => 'Think visually like a 2D + 3D science explainer: show objects moving, zooming, splitting, comparing sizes, step-by-step numbers, and cause-and-effect arrows.',
            'diagram_whiteboard' => 'Prefer clean diagram and whiteboard visuals: labelled parts, sorting keep/ignore details, step-by-step worked derivations.',
            'hybrid_2d_3d' => 'Mix crisp 2D labels with vivid 3D visual metaphors, layered depth models, rotating objects, and trajectories in your visual descriptions.',
            'cinematic_3d_experimental' => 'Direct an immersive 3D educational film (a cartoon-style guide teacher appears only in scenes where pointing, gesturing or demonstrating really helps the learner): every scene needs a concrete action tied to its narration (objects moving, splitting, combining, being measured or compared), cause-and-effect arrows, analogies for abstract ideas, and sentence-timed animation cues. Use only chapter-supported facts and examples.',
            'cinematic_video_explanation' => 'Direct an educational film, not a slide deck: a connected visual story built from the chapter’s own examples, one concrete demonstration per idea, objects and steps appearing as the narration names them. Each scene must visibly explain its narration; put drawable objects and actions in the selected template params and sentence-timed animation cues. Do not ask for camera moves, lighting or environments: the renderer draws the template as given.',
        ][$config['visualStyle'] ?? 'animated_visual_explanation'] ?? '';
        if ($this->v2Modes !== null) {
            $visual = 'You direct each scene as a teacher at a board with animated pictures: you are given a catalogue of visual components (maths models, number lines and worked steps; board writing; diagrams; 3D solids). Compose every scene from them so the picture is BUILT on the words as they are spoken, one idea at a time, never everything at once. Choose a component by what the idea needs, never by habit, and mix whiteboard, 2D and' . (in_array('3d', $this->v2Modes, true) ? ' 3D' : ' (no 3D in this style)') . ' inside one scene where it helps.';
        }
        $cinematicGrounding = $cinematic
            ? 'For this style, use only this selected chapter’s Curriculum, Textbook, Concept Intelligence evidence, and Learning Objectives. Teacher notes and everyday examples may guide emphasis but must not add unsupported facts. Keep narration simple, age-appropriate, and natural when spoken.'
            : '';

        // Restored from 1b6069f0a: a merge dropped these two, so the prompt below read undefined variables and every plan failed.
        $language = ['en-IN' => 'simple, natural Indian English'][$config['language'] ?? 'en-IN'] ?? ('the language with code ' . ($config['language'] ?? 'en-IN'));
        $voice = str_contains((string) ($config['voice'] ?? ''), 'male') && !str_contains((string) ($config['voice'] ?? ''), 'female') ? 'a male' : 'a female';

        return "You are a master Indian school teacher and visual explainer director writing a chapter video script for standard {$brief['grade']} {$brief['subject']}. "
            . "Voice & persona: {$tone}. Reading level: {$brief['level']['style']} Target about {$brief['level']['avg_sentence_words']} words per sentence — crisp, natural spoken {$language}, written to be read by {$voice} voice and easy for a standard {$brief['grade']} child to follow. "
            . $this->subjectGuide($brief['subject'])
            . 'DEMONSTRATE, DO NOT PRESENT: every scene is a small demonstration or worked explanation the learner watches happen (things appear, move, combine, change or get measured in the order the narration says them), never a slide of bullet points read aloud. Reveal things in the order the narration says them and never show a result before the sentence that states it. Choose a visual by what teaches that idea best, not to add variety; repeating a template is fine when it is still the clearest way. Use a character or guide only when a gesture or demonstration needs one; most scenes should have none. '
            . 'Accuracy: any calculation you write must be done correctly step by step (check each result before writing it), and a formula, diagram label or scientific demonstration must match the textbook. Use only visuals the template catalogue lists; never describe an effect the catalogue cannot draw. '
            . 'TEACH, DO NOT RECITE DEFINITIONS: Never sound like a textbook summary or encyclopedia. Never say stiff phrases like "an account of the methods used to find truth" or "a compact statement". First spark curiosity with a concrete question or scene, explain the intuition in simple words, walk through a real example or actual sample calculation step by step, and then name the scientific rule or term clearly. '
            . "{$examples} {$visual} {$cinematicGrounding} "
            . ($this->v2Modes !== null ? 'MATHS (this overrides the spoken-formatting rule for numbers): write every number, fraction and operation in narration with digits and symbols exactly as a student writes it ("3/4 + 1/2 = 5/4", "-5/7", "2 × 3", "(-2/3) × (9/4)"); a speech layer reads them aloud as words, so never spell maths out in words and never add pronunciation hints. Every number shown on screen is checked by exact arithmetic and a wrong one blocks the video, so work each calculation out carefully. ' : '')
            . 'Grounding: Base every scientific definition, story, and fact on the provided textbook passages and concepts — never invent fake textbook facts. When walking through an estimation or formula, use concrete sample numbers explicitly (say "For example, imagine four people..."), and explain every name/label that appears on screen aloud in the narration. '
            . 'Spoken formatting: Narration is read aloud by TTS — NO markdown, NO bullets, NO bracketed stage notes. Write units and symbols as spoken words in narration ("five milligrams", "twenty-five kilograms", "two thousand kilocalories", "metres per second", "capital F equals m times a") while keeping clean symbols ("5 mg", "25 kg", "F = m × a") inside visual params and on_screen_text. '
            . 'Ask one short engaging question at a time (under 14 words) and never join two questions with "or" or "and". '
            . 'Reply with one JSON object only, no prose, no code fences.';
    }

    private function catalogue(array $config = [], bool $brief = false): string
    {
        if ($this->v2Modes !== null) {
            $d = $this->v2->digest($config, $brief);

            return $d['text'] . "\n### Layout presets and their regions (a panel's \"region\" must be one of these)\n" . $d['layouts'];
        }
        $lines = [];
        foreach ((array) config('video_visuals.templates') as $name => $t) {
            $shape = [];
            foreach ($t['params'] as $param => $type) {
                $opt = str_ends_with($type, '?') ? ' (optional)' : '';
                $shape[] = '"' . $param . '": ' . [
                    'string' => '"text"', 'int' => '0', 'bool' => 'true', 'list' => '["short text", "short text"]',
                    'pairs' => '[{"label":"short","note":"one line"}, {"label":"short","note":"one line"}]',
                    'side' => '{"heading":"short","items":["short text"]}',
                ][rtrim($type, '?')] . $opt;
            }
            $main = ((array) config('video_visuals.item_lists'))[$name] ?? null;
            $lines[] = '- ' . $name . ': ' . $t['use'] . ' params exactly: {' . implode(', ', $shape) . '}' . ($main ? ' Main list for animation "items": "' . $main . '"' . ($name === 'cause_effect' ? ' (item 0 is the cause).' : '.') : '');
        }

        return implode("\n", $lines);
    }

    /** How this kind of subject is best taught on screen. Matched on the subject's name only; an unknown subject gets the general guide. */
    private function subjectGuide(string $subject): string
    {
        $s = mb_strtolower($subject);
        $guides = [
            '/math|arithmetic|algebra|geometry|statistics/' => 'Subject guide (mathematics): teach by building the idea from one concrete example, then the rule. Show every calculation step by step with real numbers on screen, one step per spoken sentence, and name each symbol the first time it appears. Make operations visible: a number line (math_model, kind number_line) for order, position, negatives and numbers between two numbers; fraction bars (math_model, kind fraction_bar) for comparing, adding and equivalent fractions; process_flow or equation_walkthrough for the written steps of a calculation; comparison for a before/after or a correct/incorrect method. Use a plain text list only when no picture of the idea exists. Prefer a picture that moves or fills over a card that only repeats the words.',
            '/physic|chemi|science|biolog|environment|evs/' => 'Subject guide (science): teach by observation and cause and effect. Show the setup, what changes, and what it means; name the parts of every diagram aloud; use real measured values from the chapter only. Prefer experiment_demo, cause_effect, labeled_diagram, process_flow, cycle and animated_illustration.',
            '/history|civics|political|social|geograph|econom|polity|democra/' => 'Subject guide (social science): teach through a sequence of events, places and people with the reason each mattered. Anchor every date, place and name in the textbook; show change over time and cause and effect. Prefer timeline, cause_effect, comparison, real_life_example and process_flow.',
            '/english|hindi|gujarati|sanskrit|language|grammar|literature/' => 'Subject guide (language): teach with short example sentences taken from the chapter, shown and read aloud, then the rule. Contrast right and wrong usage. Prefer comparison, misconception_fix, whiteboard_sort and real_life_example.',
            '/comput|informatics|coding|\bit\b|ict/' => 'Subject guide (computing): teach by tracing what happens to data step by step. Show inputs, the steps and the output. Prefer process_flow, cycle, labeled_diagram and cause_effect.',
        ];
        foreach ($guides as $pattern => $text) {
            if (preg_match($pattern, $s)) {
                return $text . ' ';
            }
        }

        return 'Subject guide: teach one idea at a time from a concrete example to the rule, and show on screen what the narration is talking about at that moment. ';
    }

    /**
     * How long a scene's narration should be, from what it has to teach: more and harder concepts get more sentences, an opening, recap
     * or check gets few. 'concise' and quick revision shorten it, 'detailed' and deep dives lengthen it. Words are capped so the voice
     * and the 2500-character edit limit are never exceeded.
     *
     * @param list<array<string,mixed>> $concepts
     * @return array{min_sentences:int,max_sentences:int,max_words:int}
     */
    public function narrationBudget(array $concepts, string $template, int $avgWords, array $config): array
    {
        $revisit = in_array($template, (array) config('video_visuals.revisiting'), true);
        $weights = ['easy' => 1, 'medium' => 2, 'moderate' => 2, 'hard' => 3, 'difficult' => 3];
        $points = 0;
        foreach ($concepts as $c) {
            $points += $weights[strtolower((string) ($c['difficulty'] ?? ''))] ?? 2;
        }
        if ($template === 'knowledge_check') {
            [$min, $max] = [2, 4];
        } elseif ($revisit || $template === 'concept_intro') {
            [$min, $max] = [3, 5];
        } else {
            $target = 3 + max(1, $points);
            // Every concept in the scene gets room to be explained: at least two sentences each, whatever the video type asks for.
            $floor = 2 * count($concepts) + 2;
            [$min, $max] = [max(4, $target - 1, $floor), max(min(12, $target + 2), $floor + 2)];
        }
        $shift = match ($config['videoType'] ?? 'full_chapter') {
            'quick_revision' => -2,
            'concept_deep_dive' => 2,
            default => 0,
        } + match ($config['durationMode'] ?? 'auto') {
            'concise' => -1,
            'detailed' => 1,
            default => 0,
        };
        // Shorter choices (quick revision, concise) never cut below the coverage floor of a teaching scene.
        $min = max(2, $min + $shift);
        if (!$revisit && $template !== 'concept_intro' && $template !== 'knowledge_check') {
            $min = max($min, 2 * count($concepts) + 2);
        }
        $max = max($min + 1, min(18, $max + $shift));

        return ['min_sentences' => $min, 'max_sentences' => $max, 'max_words' => min(self::MAX_NARRATION_WORDS, (int) round($max * ($avgWords + 3)))];
    }

    /** Cuts at a word boundary, so a limit never leaves half a word or a dangling fragment in a direction the renderer reads. */
    private static function clip(string $text, int $max): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut, " ,;:-");
    }

    private function conceptLines(array $brief): string
    {
        $out = [];
        foreach ($brief['concepts'] as $c) {
            $out[] = json_encode(['id' => $c['id'], 'topic' => $c['topic'], 'name' => $c['name'], 'what' => mb_substr($c['definition'], 0, 160), 'difficulty' => $c['difficulty']], JSON_UNESCAPED_UNICODE);
        }

        return implode("\n", $out);
    }

    /**
     * The outline, checked for the textbook's teaching order with the same rule the validator applies to the finished plan. A concept taught well before
     * an earlier one used to surface only after every scene was written, where repair cannot merge or move scenes. The model gets ONE corrective re-ask
     * naming the offending scenes; the better of the two outlines is kept, and no scene or concept is ever dropped here.
     *
     * @param array<string,mixed> $brief
     * @param array<string,mixed> $config
     * @return array{title:string,summary:string,scenes:list<array<string,mixed>>}
     */
    private function orderedOutline(array $brief, array $config): array
    {
        $outline = $this->outline($brief, $config);
        $problems = $this->outlineOrderProblems($brief, $outline);
        if ($problems === []) {
            return $outline;
        }
        $feedback = "\n\nCORRECTION: your previous outline broke the textbook teaching order. " . implode(' ', $problems)
            . ' Group only concepts that are neighbours in the list above; put every concept in the scene that matches its position in the list. Return the complete outline again.';
        try {
            $second = $this->outline($brief, $config, $feedback);
        } catch (RuntimeException) {
            return $outline;
        }

        return count($this->outlineOrderProblems($brief, $second)) < count($problems) ? $second : $outline;
    }

    /**
     * @param array<string,mixed> $brief
     * @param array<string,mixed> $outline
     * @return list<string> one sentence per scene that teaches an earlier concept after a later one (same tolerance as PlanValidator)
     */
    private function outlineOrderProblems(array $brief, array $outline): array
    {
        $orderOf = [];
        $names = [];
        foreach ($brief['concepts'] as $idx => $c) {
            $orderOf[$c['id']] = $idx;
            $names[$c['id']] = (string) $c['name'];
        }
        $revisiting = (array) config('video_visuals.revisiting');
        $maxSeen = -1;
        $problems = [];
        foreach (array_values((array) ($outline['scenes'] ?? [])) as $i => $s) {
            if (in_array($s['template'] ?? '', $revisiting, true) || in_array($s['role'] ?? '', ['hook', 'worked_example', 'practice', 'recap'], true)) {
                continue;
            }
            $idxs = array_values(array_filter(array_map(fn ($cid) => $orderOf[(int) $cid] ?? null, (array) ($s['concept_ids'] ?? [])), fn ($x) => $x !== null));
            if ($idxs === []) {
                continue;
            }
            if (min($idxs) < $maxSeen - 3) {
                $late = array_search($maxSeen, $orderOf, true);
                $problems[] = 'Scene ' . ($i + 1) . ' ("' . ($s['title'] ?? '') . '") teaches "' . ($names[array_search(min($idxs), $orderOf, true)] ?? '') . '" after "' . ($names[$late] ?? '') . '", which comes later in the list.';
            }
            $maxSeen = max($maxSeen, max($idxs));
        }

        return $problems;
    }
    /** @return array{title:string,summary:string,scenes:list<array<string,mixed>>} */
    private function outline(array $brief, array $config, string $feedback = ''): array
    {
        if ($this->v2Modes !== null) {
            return $this->outlineV2($brief, $config, $feedback);
        }
        $range = $this->sceneRange($brief, $config);
        $limit = (int) config('video_generation.max_scenes', 40);
        $kind = ['full_chapter' => 'a full chapter explanation', 'concept_deep_dive' => 'a deep-dive that explains each concept slowly with a worked example', 'quick_revision' => 'a quick revision of definitions, key points and common mistakes'][$config['videoType'] ?? 'full_chapter'] ?? 'a chapter explanation';
        $cinematicDirection = self::isCinematicStyle($config)
            ? "Cinematic scene design: build a connected visual story from the chapter’s real examples. Avoid title-card, bullet-slide, or generic stock-scene thinking. Prefer experiment, real-life example, animated illustration, process, cycle, or model-simplification templates when they directly teach the concept. Connect each scene to the next through the story itself (the example or question it ends on), not through effects; every visual must directly support its narration, and no visual fact may be absent from the supplied sources.\n"
            : '';
        // The 3D film draws its own objects from the narration; the flat number line / fraction bars would only fall back to generic shapes there.
        if (($config['visualStyle'] ?? '') === 'cinematic_3d_experimental') {
            $cinematicDirection .= "Do not use the math_model template in this style (the 3D film cannot draw a number line or fraction bars); show numbers as labelled objects through the other templates.
";
        }
        $notes = trim((string) ($config['teacherNotes'] ?? ''));
        $required = array_map(fn ($o) => $o['code'] . ': ' . $o['text'], array_values(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? 'relevant') === 'relevant')));
        $review = array_map(fn ($o) => $o['code'] . ': ' . $o['text'], array_values(array_filter($brief['outcomes'], fn ($o) => ($o['relevance'] ?? '') === 'uncertain')));
        $outcomes = $required;

        $checkRule = $range['checks'] > 0
            ? "- Insert exactly {$range['checks']} short knowledge_check scene(s) at natural milestones: after a major topic cluster, never first, never last, never next to each other. Each check assesses the HARDEST or most easily confused concept(s) taught since the last check, or a major outcome not yet assessed; give every check a different kind of question (a definition, a calculation, spotting a mistake, choosing the right method); never repeat a question or test a trivial fact. List the tested concept ids in \"revisits\", never in \"concept_ids\". A knowledge check asks one question with options, gives thinking time, then shows the answer and why.\n"
            : "- Do not insert knowledge_check scenes in this video.\n";
        $digest = $this->brief->outlineDigest($brief);
        $prompt = "Plan {$kind} of the chapter \"{$brief['chapter']}\" ({$brief['subject']}, standard {$brief['grade']}).\n"
            . ($digest !== '' ? "Textbook chapter highlights & real examples (use this narrative arc):\n{$digest}\n\n" : '')
            . "Concepts, IN THE TEXTBOOK'S TEACHING ORDER (one per line):\n" . $this->conceptLines($brief) . "\n"
            . ($required ? "Learning outcomes of THIS chapter ({$brief['curriculum']['name']}) - every one must be taught:\n" . implode("\n", $required) . "\n" : '')
            . ($review ? "Possibly related outcomes (map one to a scene ONLY if that scene really teaches it; otherwise leave it out; never invent teaching for them):\n" . implode("\n", $review) . "\n" : '')
            . ($notes !== '' ? "Teacher guidance (follow it): {$notes}\n" : '')
            . "Visual templates you may choose from:\n" . $this->catalogue($config) . "\n\n"
            . $cinematicDirection
            . "Group the concepts into scenes. RULES:\n"
            . "- Keep the textbook order. Group closely linked concepts that share the same textbook example or idea into ONE clear scene (1 to 3 concepts per scene, about {$range['per_scene']} on average) so the flow feels unified — never split one simple example into 3 tiny scenes, and never cram unrelated topics together.\n"
            . "- Every concept id appears in exactly ONE teaching scene. Never repeat a concept in a second teaching scene, and never merge scenes that teach different concepts to save space. Aim for roughly {$range['min']} to {$range['max']} scenes total, and never more than {$limit} (every concept must still be taught).\n"
            . "- Scene 1 MUST be an intriguing curiosity hook from the chapter (template concept_intro, no concept ids needed).\n"
            . $checkRule
            . "- The final scene MUST be a recap (template recap, listing key concept ids in \"revisits\").\n"
            . "- Keep the lesson one connected story: each scene continues from the one before (same example, same objects, same labels where the idea continues), and its title says what it adds.\n"
            . "- Map each scene to the curriculum outcome codes it helps achieve, using ONLY the codes listed above exactly as written (no suffixes); every outcome of THIS chapter must be mapped to at least one scene. Outcomes that are not listed belong to other chapters: never map or teach them.\n"
            . "- Pick for each scene the template that TEACHES that idea best (animated_illustration, model_simplification, whiteboard_sort, experiment_demo, equation_walkthrough, real_life_example, cycle, timeline, graph_trend, comparison, misconception_fix, labeled_diagram, process_flow), following the subject guide. Do not vary just for variety: repeat a template as often as it is the clearest way to teach. Use a template only for ideas it can really show (a cycle needs a loop, a timeline needs time order, an equation needs a formula in the chapter).\n"
            . 'JSON: {"title":"video title","summary":"one sentence","scenes":[{"title":"short title","concept_ids":[numbers],"outcome_codes":["codes"],"template":"name","revisits":[numbers]}]}';

        $out = $this->ask($this->system($brief, $config), $prompt . $feedback, 9000);
        $known = array_column($brief['concepts'], 'id');
        $scenes = [];
        foreach ((array) ($out['scenes'] ?? []) as $s) {
            $title = trim((string) ($s['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $scenes[] = [
                'title' => mb_substr($title, 0, 120),
                'concept_ids' => array_values(array_filter(array_map('intval', (array) ($s['concept_ids'] ?? [])), fn ($id) => in_array($id, $known, true))),
                'outcome_codes' => array_values(array_filter(array_map('strval', (array) ($s['outcome_codes'] ?? [])))),
                'template' => (string) ($s['template'] ?? ''),
                'revisits' => array_values(array_filter(array_map('intval', (array) ($s['revisits'] ?? [])), fn ($id) => in_array($id, $known, true))),
            ];
        }
        if (count($scenes) < 3) {
            throw new RuntimeException('The model did not return a usable outline.');
        }

        // Never trimmed: a scene past the limit stays in the plan and the validator reports it, so no concept is silently dropped.
        $byId = [];
        foreach ($brief['concepts'] as $c) {
            $byId[$c['id']] = $c;
        }
        foreach ($scenes as $i => $s) {
            $role = $i === 0 ? 'concept_intro' : ($i === count($scenes) - 1 ? 'recap' : $s['template']);
            $template = in_array($s['template'], (array) config('video_visuals.revisiting'), true) || $i === 0 ? $role : $s['template'];
            $scenes[$i]['narration_budget'] = $this->narrationBudget(array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $s['concept_ids']))), $template, (int) $brief['level']['avg_sentence_words'], $config);
        }

        return ['title' => mb_substr(trim((string) ($out['title'] ?? '')) ?: $brief['chapter'], 0, 200), 'summary' => mb_substr(trim((string) ($out['summary'] ?? '')), 0, 400), 'scenes' => $scenes];
    }

    /** @return array{title:string,summary:string,scenes:list<array<string,mixed>>} */
    private function outlineV2(array $brief, array $config, string $feedback = ''): array
    {
        $range = $this->sceneRange($brief, $config);
        $kind = ['full_chapter' => 'a full chapter explanation', 'concept_deep_dive' => 'a deep-dive that explains each concept slowly with a worked example', 'quick_revision' => 'a quick revision of definitions, key points and common mistakes'][$config['videoType'] ?? 'full_chapter'] ?? 'a chapter explanation';
        $notes = trim((string) ($config['teacherNotes'] ?? ''));
        $outcomes = array_map(fn ($o) => $o['code'] . ': ' . $o['text'], $brief['outcomes']);
        $solved = (bool) ($config['solvedExamplesEnabled'] ?? true);
        $practice = (bool) ($config['practiceQuestionsEnabled'] ?? true);
        $digest = $this->brief->outlineDigest($brief);
        $prompt = "Plan {$kind} of the chapter \"{$brief['chapter']}\" ({$brief['subject']}, standard {$brief['grade']}).\n"
            . ($digest !== '' ? "Textbook chapter highlights & real examples (use this narrative arc):\n{$digest}\n\n" : '')
            . "Concepts, IN THE TEXTBOOK'S TEACHING ORDER (one per line):\n" . $this->conceptLines($brief) . "\n"
            . ($outcomes ? "Curriculum learning outcomes ({$brief['curriculum']['name']}):\n" . implode("\n", $outcomes) . "\n" : '')
            . ($notes !== '' ? "Teacher guidance (follow it): {$notes}\n" : '')
            . "Every scene has a ROLE: hook (a curiosity opener from everyday life), teach (introduces and explains concepts with one drawn example), worked_example (one complete solved example, step by step), practice (a question the viewer tries before the answer is revealed), recap (a closing summary).\n"
            . "RULES:\n"
            . "- Keep the textbook order. Group closely linked concepts that share the same example into ONE teach scene (1 to 3 concepts per scene, about {$range['per_scene']} on average); never split one simple example into tiny scenes and never cram unrelated topics together.\n"
            . "- Every concept id appears in exactly ONE teach scene, in \"concept_ids\". Aim for roughly {$range['min']} to {$range['max']} teach scenes; hook, worked_example, practice and recap scenes are extra.\n"
            . "- Scene 1 MUST be the hook (no concept ids). The final scene MUST be the recap.\n"
            . ($solved ? "- After each major topic cluster add a worked_example scene that solves a textbook example (or one in the textbook's style) completely. Its concept ids go in \"revisits\", NEVER in \"concept_ids\".\n" : "- Do NOT add worked_example scenes (solved examples are switched off); teach scenes still work their own example through.\n")
            . ($practice ? "- After the worked example add a practice scene with a question on the same idea (\"revisits\" lists its concept ids, never \"concept_ids\"). Roughly one practice scene for every two or three teach scenes.\n" : "- Do NOT add practice scenes (practice questions are switched off).\n")
            . "- Map each scene to the curriculum outcome codes it helps achieve, using ONLY the codes listed above exactly as written; every outcome code must be mapped to at least one scene.\n"
            . "- Do not choose visuals here; they are composed when each scene is written.\n"
            . 'JSON: {"title":"video title","summary":"one sentence","scenes":[{"title":"short title","role":"hook|teach|worked_example|practice|recap","concept_ids":[numbers],"outcome_codes":["codes"],"revisits":[numbers]}]}';

        $out = $this->ask($this->system($brief, $config), $prompt . $feedback, 9000);
        $known = array_column($brief['concepts'], 'id');
        $roles = ['hook', 'teach', 'worked_example', 'practice', 'recap'];
        $scenes = [];
        foreach ((array) ($out['scenes'] ?? []) as $s) {
            $title = trim((string) ($s['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $role = in_array($s['role'] ?? '', $roles, true) ? (string) $s['role'] : 'teach';
            if (($role === 'worked_example' && !$solved) || ($role === 'practice' && !$practice)) {
                continue;
            }
            $revisits = array_values(array_filter(array_map('intval', (array) ($s['revisits'] ?? [])), fn ($id) => in_array($id, $known, true)));
            $ids = array_values(array_filter(array_map('intval', (array) ($s['concept_ids'] ?? [])), fn ($id) => in_array($id, $known, true)));
            if (in_array($role, ['worked_example', 'practice', 'recap', 'hook'], true)) {
                // These roles revisit; a concept id listed as taught here would count as a second lesson.
                $revisits = array_values(array_unique(array_merge($revisits, $ids)));
                $ids = [];
            }
            $scenes[] = [
                'title' => mb_substr($title, 0, 120), 'role' => $role, 'template' => VisualEngineV2::TEMPLATE, 'concept_ids' => $ids, 'revisits' => $revisits,
                'outcome_codes' => array_values(array_filter(array_map('strval', (array) ($s['outcome_codes'] ?? [])))),
            ];
        }
        if (count($scenes) < 3) {
            throw new RuntimeException('The model did not return a usable outline.');
        }

        return ['title' => mb_substr(trim((string) ($out['title'] ?? '')) ?: $brief['chapter'], 0, 200), 'summary' => mb_substr(trim((string) ($out['summary'] ?? '')), 0, 400), 'scenes' => array_slice($scenes, 0, (int) config('video_generation.max_scenes', 40))];
    }

    /** What the model is told about the visual half of a v2 scene. */
    private function sceneSpecV2(array $config): string
    {
        $max = max(1, (int) config('video_generation.visual_engine_v2.max_panels', 4));
        $three = in_array('3d', (array) $this->v2Modes, true) ? 'At most ONE panel per scene may be 3D (a component whose modes are only 3d).' : 'This style has NO 3D: use only whiteboard and 2D components.';

        return 'Each scene: {"title":"","role":"the role given for this scene","narration":"4 to 7 natural spoken sentences","source_refs":[{"quote":"a sentence copied EXACTLY from the textbook passages or evidence given"}],'
            . '"visual":{"template":"scene_v2","description":"one sentence: what the viewer sees and how it builds up","params":{ONE scene object, below}},'
            . '"on_screen_text":["3 to 5 crisp callouts / key numbers / takeaways, in order with the sentences"],'
            . '"voice_direction":{"pace":"slow|steady|brisk","tone":"one or two words","emphasis":["words to stress"],"pauses":[{"after_sentence":2,"ms":450}]}}. '
            . 'The scene object (visual.params) is {"version":2,"layout":{"preset":"full|split|split-wide-left|split-wide-right|stack|board-side|triptych|stage-strip"},"background":"paper|board|plain|dark","panels":[{"id":"p1","component":"a component id from the catalogue","region":"a region of the chosen preset (omit for the only/main one)","params":{that component\'s params EXACTLY as the catalogue gives them},"enter":{"sentence":0},"transition":{"type":"fade"}}]}. '
            . 'Time references (enter, exit, lines\' "at", cues): ' . str_replace("\n", ' ', $this->v2->digest($config, true)['atHelp']) . ' '
            . 'RULES FOR THE VISUALS: '
            . '(1) Sentences are numbered from 0 here. To make something appear when a word is spoken use {"sentence":k,"say":"two or three words copied EXACTLY from sentence k"}; NEVER write {{markers}} or cue ids in the narration. '
            . "(2) At most {$max} panels per scene. {$three} "
            . '(3) The first panel may appear at the start; every later panel needs an "enter" on the sentence or spoken word that introduces it, so the picture builds with the voice. Something new must appear on screen at least every 12 seconds of narration. '
            . '(4) Everything on screen is spoken: each number and expression shown must be said in the narration, and every maths parameter must be exactly right. '
            . '(5) Roles. hook: a real-life curiosity, 3 or 4 sentences, one striking picture. teach: explain the idea and draw ONE example step by step. worked_example: solve ONE example completely, one step per sentence, with maths.worked_steps (or maths.equation_steps, a fraction or number-line component) ending on the final answer. '
            . 'practice: state the question in the first sentence or two, then a sentence that says exactly "Pause the video and think about it.", with a voice_direction pause after that sentence of 4000 to 8000 ms; then reveal the solution step by step in the later sentences with the answer last (a worked_steps panel whose lines appear one per sentence). recap: 3 to 5 key points with board.keypoints, one per sentence. '
            . '(6) hook, practice and recap scenes need no source_refs. '
            . '(7) Make it cinematic: add one or two camera moves per scene in params.camera, [{"at":{"sentence":k},"focus":"a panel id","zoom":1.15,"ms":900}], to push in on what is being explained, then {"at":{"sentence":j}} with no focus to return to the whole stage. The stage colour is set for you.';
    }

    private function sceneSpec(array $config): string
    {
        if ($this->v2Modes !== null) {
            return $this->sceneSpecV2($config);
        }
        $cinematicSpec = self::isCinematicStyle($config)
            ? ' For this style, the visual description names the setting and the concrete things the scene shows (objects the narration mentions); encode visible details in the template params and animation actions. Do not describe camera moves, lighting or transitions: the renderer does not draw them from the plan.'
            : '';
        $body = <<<'TXT'
Each scene: {"title":"","narration":"natural spoken sentences, as many as the scene needs within its narration_budget (min_sentences to max_sentences; never more than max_words words unless a concept would otherwise be left unexplained): a harder or larger idea gets more sentences, a simple one fewer, and nothing is padded (hook -> step-by-step explanation with concrete example/numbers -> clear takeaway)","source_refs":[{"quote":"a sentence copied EXACTLY from the textbook passages or evidence given"}],"visual":{"template":"one catalogue name","description":"concrete visual scene direction in at most 600 characters (what is drawn, what moves or changes, which labels appear), using only what the chosen template can draw","animation_sequence":[{"at_sentence":1,"action":"short 4-8 word caption of what appears or changes","items":[1]}],"params":{ the params that template needs }},"on_screen_text":["0 to 3 very short labels (at most 6 words each): only numbers, terms or labels the picture needs; an empty list is right when the picture and the narration already say it"],"voice_direction":{"pace":"slow|steady|brisk","tone":"one or two words","emphasis":["words to stress"],"pauses":[{"after_sentence":2,"ms":450}]}}.
TXT;
        $rules = <<<'TXT'
 CRITICAL RULES:
(1) Animate what can be shown: give an animation_sequence entry for each sentence that describes something to see (an object, a step, a label, a calculation step, a change); a sentence that only talks needs none. An action is a short caption of what appears or changes (for example "Water enters the root"), never an instruction such as "Show a slide" or "Display text".
(2) Synchronise by name: when a sentence introduces specific items of the template's main list (the catalogue names it), put their numbers in "items" (1-based; several items in one sentence appear one after another; one item per sentence is fine; the counts of sentences, entries and items need not match). Items you do not number are spread evenly. Keep the main list to at most 6 short items. Only templates whose catalogue line names a main list accept "items"; for any other template leave "items" out. When one sentence reveals several items, its action names all of them together.
(3) Reveal progressively: never show a result, answer or conclusion before the sentence that states it. In a worked calculation each step and the final result are separate items, revealed at their own sentences, and the narration says the numbers it shows.
(4) Whatever name, number, or formula appears in params or on_screen_text MUST be spoken and clearly explained in narration.
(5) Sample numbers that are not in the textbook must be introduced in the narration with "for example", "suppose" or "imagine", so the learner knows they are illustrative and not textbook facts. Check every calculation before writing it.
(6) A knowledge_check scene: sentence 1 asks the question and the next sentence(s) read the options; one sentence then invites thinking ("Think about it for a moment") and does NOT say the answer; the sentence that states the correct answer carries "reveal":true in its animation_sequence entry; the sentences after it explain WHY in simple words from the textbook. params.explanation is that reason in one short sentence (at most 110 characters); answer_index counts from 0.
(7) Opening, knowledge_check, and recap scenes need no source_refs.
TXT;

        return $body . $cinematicSpec . $rules;
    }

    /**
     * @param array<string,mixed> $outline
     * @param list<array<string,mixed>> $chunk
     * @return list<array<string,mixed>>
     */
    private function author(array $brief, array $config, array $outline, array $chunk, int $offset, array $written = []): array
    {
        $byId = [];
        foreach ($brief['concepts'] as $c) {
            $byId[$c['id']] = $c;
        }
        $total = count($outline['scenes']);
        $items = [];
        foreach ($chunk as $i => $s) {
            $n = $offset + $i + 1;
            $role = $this->v2Modes !== null ? (string) ($s['role'] ?? 'teach') : ($n === 1 ? 'opening' : ($n === $total ? 'closing recap' : 'teaching'));
            $items[] = [
                'number' => $n, 'role' => $role, 'title' => $s['title'], 'template' => $s['template'],
                // A short sample can say how its pictures should be mixed; real plans leave the choice to the model.
                ...(isset($s['direction']) ? ['visual_direction' => (string) $s['direction']] : []),
                'concepts' => array_map(fn ($id) => $byId[$id], $s['concept_ids']),
                'revisits' => array_map(fn ($id) => $byId[$id]['name'] ?? $id, $s['revisits']),
                'narration_budget' => $s['narration_budget'] ?? $this->narrationBudget(array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $s['concept_ids']))), (string) $s['template'], (int) $brief['level']['avg_sentence_words'], $config),
                'outcomes' => array_values(array_filter(array_map(fn ($code) => $this->outcomeText($brief, $code), $s['outcome_codes']))),
            ];
        }
        $notes = trim((string) ($config['teacherNotes'] ?? ''));
        $chunkConcepts = [];
        foreach ($chunk as $s) {
            foreach ($s['concept_ids'] as $cid) {
                if (isset($byId[$cid])) {
                    $chunkConcepts[$cid] = $byId[$cid];
                }
            }
        }
        $passages = $this->brief->textbookPassages($brief, array_values($chunkConcepts));
        $flow = '';
        if ($written !== []) {
            $prev = end($written);
            $last = Narration::sentences((string) ($prev['narration'] ?? ''));
            $flow .= 'Continuity: the scene before this group is "' . ($prev['title'] ?? '') . '" (' . ($prev['visual']['template'] ?? '') . ') and ended with: "' . ($last ? end($last) : '') . '". The first scene below opens by picking up from it in one natural sentence (same example, objects and labels where the idea continues). ';
        }
        $after = $outline['scenes'][$offset + count($chunk)]['title'] ?? null;
        $flow .= 'Each scene ends with a sentence that leads into the next one' . ($after !== null ? '; the scene after this group is "' . $after . '"' : '; the last scene closes the whole video') . ".\n";
        $build = fn (array $subset): string => "Video: {$outline['title']}. Full outline (for sequence, so you do not repeat what other scenes teach): " . json_encode(array_column($outline['scenes'], 'title'), JSON_UNESCAPED_UNICODE) . "\n"
            . ($notes !== '' ? "Teacher guidance (follow it): {$notes}\n" : '')
            . ($passages !== '' ? "Actual textbook passages for this section (use its real stories, examples, activities, and exact facts):\n{$passages}\n\n" : '')
            . ($this->v2Modes !== null ? "Visual components (compose every scene from these only):\n" : "Visual templates:\n") . $this->catalogue($config) . "\n\n"
            . $flow
            . 'Write ONLY these scenes (explain clearly step by step using the textbook passages, concept evidence, examples, and misconceptions): ' . json_encode($subset, JSON_UNESCAPED_UNICODE) . "\n"
            . $this->sceneSpec($config) . "\n"
            . 'Return {"scenes":[{"number":N, ...}]} with exactly one object per scene above, each carrying the "number" it was given.';

        // A reply may be cut off, numbered from 1, or hold fewer scenes than asked. Scenes already written are kept; only the missing ones are
        // asked for again (the whole group, then smaller groups, then one by one), so one lost scene never costs the scenes around it.
        $expected = array_map(fn ($it) => ['number' => $it['number'], 'title' => (string) $it['title']], $items);
        $found = [];
        $lastError = null;
        for ($attempt = 0; $attempt < self::AUTHOR_ATTEMPTS; $attempt++) {
            $pending = array_values(array_filter($items, fn ($it) => !isset($found[$it['number']])));
            if ($pending === []) {
                break;
            }
            // The last attempts ask for a single scene per call: the smallest request that can still succeed.
            $batches = $attempt >= 1 && count($pending) > 1 && $attempt === self::AUTHOR_ATTEMPTS - 1 ? array_map(fn ($it) => [$it], $pending) : [$pending];
            foreach ($batches as $batch) {
                try {
                    $out = $this->ask($this->system($brief, $config), $build($batch), 14000, true);
                } catch (RuntimeException $e) {
                    // The first call keeps its clear failure; a later call that fails leaves the scenes already found untouched and is tried again.
                    if ($attempt === 0) {
                        throw $e;
                    }
                    $lastError = $e;

                    continue;
                }
                $want = array_values(array_filter($expected, fn ($e) => in_array($e['number'], array_column($batch, 'number'), true)));
                $found += SceneMatcher::match(SceneMatcher::scenesIn($out), $want)['matched'];
            }
        }
        $written = [];
        foreach ($chunk as $i => $o) {
            $n = $offset + $i + 1;
            if (!isset($found[$n])) {
                throw new RuntimeException('The model did not write scene ' . $n . ' after ' . self::AUTHOR_ATTEMPTS . ' attempts' . ($lastError !== null ? ' (' . mb_substr($lastError->getMessage(), 0, 160) . ')' : '') . '. The scenes before it are saved; retrying continues from here.');
            }
            $written[] = $this->normalize($found[$n], $o, 's' . $n);
        }

        return $written;
    }

    /** Names the stage to a completer that meters usage and picks a model per stage; any other completer ignores it. */
    private function stage(string $stage): void
    {
        if (method_exists($this->completer, 'stage')) {
            $this->completer->stage($stage);
        }
    }

    private function outcomeText(array $brief, string $code): ?string
    {
        foreach ($brief['outcomes'] as $o) {
            if ($o['code'] === $code) {
                return $code . ': ' . $o['text'];
            }
        }

        return null;
    }

    /**
     * One scene in the plan's own shape, whatever the model sent: known fields only, sentences derived from the narration, and the
     * legacy fields the current renderer and review screen read (layout, key_points, steps) derived from the visual.
     *
     * @param array<string,mixed> $raw     what the model wrote
     * @param array<string,mixed> $outline the outline scene (concept ids, outcome codes, template) it was written for
     * @return array<string,mixed>
     */
    public function normalize(array $raw, array $outline, string $id): array
    {
        $templates = (array) config('video_visuals.templates');
        $visual = (array) ($raw['visual'] ?? []);
        $template = (string) ($visual['template'] ?? ($outline['template'] ?? ''));
        $v2 = $this->v2Modes !== null || $template === VisualEngineV2::TEMPLATE;
        $role = $v2 ? (in_array($raw['role'] ?? ($outline['role'] ?? ''), ['hook', 'teach', 'worked_example', 'practice', 'recap'], true) ? (string) ($raw['role'] ?? $outline['role']) : 'teach') : '';
        if ($v2) {
            $template = VisualEngineV2::TEMPLATE;
        }
        $narration = NarrationSplitter::questions(Narration::clean((string) ($raw['narration'] ?? '')))['text'];
        $narration = $this->speakUnits($narration);
        $sentences = Narration::sentences($narration);

        $beats = [];
        $maxPause = $v2 && $role === 'practice' ? max(1500, (int) config('video_generation.visual_engine_v2.max_think_pause_ms', 9000)) : 1500;
        foreach ($v2 ? [] : (array) ($visual['animation_sequence'] ?? []) as $b) {
            $beat = ['at_sentence' => (int) ($b['at_sentence'] ?? 0), 'action' => mb_substr(trim((string) ($b['action'] ?? '')), 0, 240)];
            // Optional synchronisation fields; a beat without them behaves exactly as before.
            $items = array_values(array_unique(array_filter(array_map('intval', array_filter((array) ($b['items'] ?? []), 'is_numeric')), fn ($i) => $i >= 0 && $i <= 20)));
            // Only templates with a main list can reveal items; for any other template the numbers could only be ignored, so they are not kept.
            if (!isset(((array) config('video_visuals.item_lists'))[$template])) {
                $items = [];
            }
            if ($items !== []) {
                $beat['items'] = $items;
            }
            if (($b['reveal'] ?? false) === true) {
                $beat['reveal'] = true;
            }
            $beats[] = $beat;
        }
        $dir = (array) ($raw['voice_direction'] ?? []);
        $pauses = [];
        foreach ((array) ($dir['pauses'] ?? []) as $p) {
            $pauses[] = ['after_sentence' => (int) ($p['after_sentence'] ?? 0), 'ms' => max(150, min($maxPause, (int) ($p['ms'] ?? 500)))];
        }
        $refs = [];
        foreach ((array) ($raw['source_refs'] ?? []) as $r) {
            $q = is_array($r) ? (string) ($r['quote'] ?? '') : (string) $r;
            if (trim($q) !== '') {
                $refs[] = ['quote' => mb_substr(trim($q), 0, 400)];
            }
        }
        $onScreen = array_slice(array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 80), (array) ($raw['on_screen_text'] ?? [])))), 0, 3);
        $params = $this->coerceParams($template, (array) ($visual['params'] ?? []));
        if ($v2) {
            // The model's scene object as written (the engine's validator judges it); only the version is defaulted, and the beats the review screen shows are derived from the panels.
            $params = (array) ($visual['params'] ?? $visual['scene'] ?? []);
            $params['version'] = 2;
            if (in_array((string) config('video_generation.visual_engine_v2.background', ''), ['paper', 'board', 'dark', 'plain'], true)) {
                $params['background'] = (string) config('video_generation.visual_engine_v2.background');
            }
            $beats = self::v2Beats($params, count($sentences));
        }

        $layout = 'bullets';
        $steps = [];
        if (isset($templates[$template])) {
            $layout = $template;
            $steps = array_values(array_filter(array_map('strval', (array) ($params['steps'] ?? $params['effects'] ?? []))));
        }

        return ($v2 ? ['role' => $role] : []) + [
            'id' => $id,
            'title' => mb_substr(trim((string) ($raw['title'] ?? ($outline['title'] ?? ''))) ?: (string) ($outline['title'] ?? $id), 0, 120),
            'concept_ids' => array_values(array_map('intval', (array) ($raw['concept_ids'] ?? ($outline['concept_ids'] ?? [])))),
            'outcome_codes' => array_values(array_map('strval', (array) ($raw['outcome_codes'] ?? ($outline['outcome_codes'] ?? [])))),
            'source_refs' => $refs,
            'narration' => $narration,
            'sentences' => $sentences,
            'visual' => ['template' => $template, 'description' => self::clip((string) ($visual['description'] ?? ''), 700), 'animation_sequence' => $beats, 'params' => $params],
            'on_screen_text' => $onScreen,
            'voice_direction' => [
                'pace' => in_array($dir['pace'] ?? '', ['slow', 'steady', 'brisk'], true) ? $dir['pace'] : 'steady',
                'tone' => mb_substr(trim((string) ($dir['tone'] ?? 'warm')), 0, 40) ?: 'warm',
                'emphasis' => array_slice(array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 40), (array) ($dir['emphasis'] ?? [])))), 0, 6),
                'pauses' => $pauses,
            ],
            // Fields the current renderer and review screen already read.
            'layout' => $layout,
            'key_points' => $onScreen,
            'steps' => array_slice($steps, 0, 5),
        ] + (isset($outline['narration_budget']) ? ['narration_budget' => $outline['narration_budget']] : []);
    }

    /**
     * The animation steps of a v2 scene, derived from when its panels and camera moves enter (a sentence number counted from 1, as the review screen
     * and the legacy sequence use). A panel with no explicit time appears at the start.
     *
     * @param array<string,mixed> $scene
     * @return list<array{at_sentence:int,action:string}>
     */
    public static function v2Beats(array $scene, int $sentences): array
    {
        $count = max(1, $sentences);
        $seen = [];
        $beats = [];
        $push = function (int $sentence, string $action) use (&$seen, &$beats, $count): void {
            $k = max(1, min($count, $sentence));
            if (!isset($seen[$k . '|' . $action])) {
                $seen[$k . '|' . $action] = true;
                $beats[] = ['at_sentence' => $k, 'action' => mb_substr($action, 0, 240)];
            }
        };
        foreach ((array) ($scene['panels'] ?? []) as $p) {
            $p = (array) $p;
            $at = (array) ($p['enter'] ?? []);
            $name = str_replace('_', ' ', (string) preg_replace('/^[a-z0-9]+\./', '', (string) ($p['component'] ?? 'visual')));
            if ($at === [] || isset($at['sentence'])) {
                $push(isset($at['sentence']) ? (int) $at['sentence'] + 1 : 1, 'Show the ' . $name);
            }
        }
        foreach ((array) ($scene['camera'] ?? []) as $c) {
            $at = (array) (((array) $c)['at'] ?? []);
            if (isset($at['sentence'])) {
                $push((int) $at['sentence'] + 1, 'Move the camera');
            }
        }
        usort($beats, fn ($a, $b) => $a['at_sentence'] <=> $b['at_sentence']);

        return $beats !== [] ? $beats : [['at_sentence' => 1, 'action' => 'Show the scene']];
    }

    /**
     * Models often send the right content in a slightly different shape (a pair as [label, note], a map of label => note, a side as one
     * "Heading: text" string). Those are put into the catalogue's shape; anything else is left for the validator to report.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private function coerceParams(string $template, array $params): array
    {
        $spec = (array) (config('video_visuals.templates')[$template]['params'] ?? []);
        foreach ($spec as $name => $type) {
            $type = rtrim($type, '?');
            $v = $params[$name] ?? null;
            if ($type === 'pairs' && is_array($v)) {
                $out = [];
                foreach ($v as $k => $item) {
                    if (is_array($item) && array_is_list($item) && isset($item[0])) {
                        $out[] = ['label' => trim((string) $item[0]), 'note' => trim((string) ($item[1] ?? ''))];
                    } elseif (is_array($item) && isset($item['label'])) {
                        $out[] = ['label' => trim((string) $item['label']), 'note' => trim((string) ($item['note'] ?? ''))];
                    } elseif (is_string($item) && !is_int($k)) {
                        $out[] = ['label' => trim((string) $k), 'note' => trim($item)];
                    } elseif (is_string($item)) {
                        $out[] = ['label' => trim($item), 'note' => ''];
                    }
                }
                $params[$name] = $out;
            } elseif ($type === 'side' && is_string($v) && trim($v) !== '') {
                [$head, $rest] = array_pad(explode(':', $v, 2), 2, '');
                $params[$name] = ['heading' => trim($head), 'items' => array_values(array_filter([trim($rest) !== '' ? trim($rest) : trim($head)]))];
            } elseif ($type === 'side' && is_array($v) && array_is_list($v) && $v !== []) {
                $params[$name] = ['heading' => (string) $name, 'items' => array_map('strval', $v)];
            } elseif ($type === 'list' && is_array($v) && !array_is_list($v)) {
                $params[$name] = array_map('strval', array_values($v));
            }
        }

        return $params;
    }

    /**
     * Sends the scenes that have errors back to the model with the exact problems, and applies its corrections: scenes replaced by id,
     * scenes removed (their unique content folded into another), scenes added. Concepts that nothing teaches are handed over in full.
     *
     * @param list<array<string,mixed>> $errors
     * @return array<string,mixed> the plan
     */
    private function repair(array $brief, array $config, array $plan, array $errors, string $stage = 'repair'): array
    {
        $this->stage($stage);
        $ids = [];
        $missing = [];
        $missingOutcomes = [];
        foreach ($errors as $e) {
            foreach (array_filter(array_merge([$e['scene'] ?? null], (array) ($e['scenes'] ?? []))) as $sid) {
                $ids[$sid] = true;
            }
            if (($e['code'] ?? '') === 'missing_concept') {
                $missing[(int) $e['concept_id']] = true;
            }
            if (($e['code'] ?? '') === 'missing_outcome') {
                $missingOutcomes[(string) $e['outcome']] = true;
            }
        }
        $affectedAll = array_values(array_filter($plan['scenes'], fn ($s) => isset($ids[$s['id']])));
        $byId = [];
        foreach ($brief['concepts'] as $c) {
            $byId[$c['id']] = $c;
        }
        $trim = fn (array $s) => array_diff_key($s, ['layout' => 1, 'key_points' => 1, 'steps' => 1, 'sentences' => 1, 'seconds' => 1]);
        $batches = $affectedAll === [] ? [[]] : array_chunk($affectedAll, self::CHUNK);
        $scenes = $plan['scenes'];

        foreach ($batches as $batchIdx => $affected) {
            $batchIds = array_flip(array_column($affected, 'id'));
            $batchErrors = array_values(array_filter($errors, function ($e) use ($batchIds, $batchIdx) {
                if (in_array($e['code'] ?? '', ['missing_concept', 'missing_outcome'], true)) {
                    return $batchIdx === 0;
                }
                foreach (array_filter(array_merge([$e['scene'] ?? null], (array) ($e['scenes'] ?? []))) as $sid) {
                    if (isset($batchIds[$sid])) {
                        return true;
                    }
                }

                return false;
            }));
            if ($batchErrors === []) {
                continue;
            }
            $context = [];
            foreach ($affected as $s) {
                foreach ($s['concept_ids'] as $cid) {
                    if (isset($byId[$cid])) {
                        $context[$cid] = $byId[$cid];
                    }
                }
            }
            if ($batchIdx === 0) {
                foreach (array_keys($missing) as $cid) {
                    if (isset($byId[$cid])) {
                        $context[$cid] = $byId[$cid];
                    }
                }
            }

            $passages = $this->brief->textbookPassages($brief, array_values($context));
            $notes = trim((string) ($config['teacherNotes'] ?? ''));
            $outcomeLines = [];
            if ($batchIdx === 0) {
                foreach (array_keys($missingOutcomes) as $code) {
                    $outcomeLines[] = $this->outcomeText($brief, (string) $code) ?? (string) $code;
                }
            }
            $prompt = 'Fix this video plan. Scene order of the whole plan: ' . json_encode(array_map(fn ($s) => $s['id'] . ' ' . $s['title'], $scenes), JSON_UNESCAPED_UNICODE) . "\n"
                . 'PROBLEMS to fix (each names its scene): ' . json_encode(array_map(fn ($e) => $e['message'], $batchErrors), JSON_UNESCAPED_UNICODE) . "\n"
                . 'Scenes with problems: ' . json_encode(array_map($trim, $affected), JSON_UNESCAPED_UNICODE) . "\n"
                . ($outcomeLines !== [] ? 'Learning outcomes no scene is mapped to yet: ' . json_encode($outcomeLines, JSON_UNESCAPED_UNICODE) . "\n" : '')
                . ($notes !== '' ? "Teacher guidance (keep following it while fixing): {$notes}\n" : '')
                . ($passages !== '' ? "Actual textbook passages for these concepts:\n{$passages}\n\n" : '')
                . 'Chapter material for the concepts involved (use its evidence quotes EXACTLY): ' . json_encode(array_values($context), JSON_UNESCAPED_UNICODE) . "\n"
                . ($this->v2Modes !== null ? "Visual components (compose every scene from these only):\n" : "Visual templates:\n") . $this->catalogue($config) . "\n"
                . "How to fix: ONLY fix the scenes in \"Scenes with problems\" (NEVER repeat unchanged scenes in your reply). A duplicate scene or concept is MERGED (keep the clearer scene, fold any unique point into it, put the removed id in \"remove\"); a concept taught nowhere is added to the closest scene or to a new scene placed in textbook order; a scene with no textbook sentence gets a source_refs quote copied exactly from the evidence; wrong visual params are completed; unsupported factual claims are removed or replaced with what the textbook actually says.\n"
                . 'Reply JSON: {"scenes":[ONLY the modified scenes keeping their "id" and concept_ids/outcome_codes],"remove":["ids to delete"],"add":[{"after":"id it follows","scene":{a complete new scene with a new "id" such as "n1"}}]}. ' . $this->sceneSpec($config);

            $out = $this->ask($this->system($brief, $config), $prompt, 14000);
            $remove = array_flip(array_map('strval', (array) ($out['remove'] ?? [])));
            // A correction that lost its "id" is paired by title, then by order when the counts agree, so a fix is never silently dropped.
            $fixes = array_values(array_filter((array) ($out['scenes'] ?? []), 'is_array'));
            $unpaired = array_values(array_filter($fixes, fn ($f) => !in_array($f['id'] ?? null, array_column($affected, 'id'), true)));
            $free = array_values(array_filter($affected, fn ($a) => !in_array($a['id'], array_column($fixes, 'id'), true)));
            foreach ($unpaired as $u => $fix) {
                $title = mb_strtolower(trim((string) ($fix['title'] ?? '')));
                foreach ($free as $f => $a) {
                    if ($title !== '' && mb_strtolower(trim((string) $a['title'])) === $title) {
                        $fixes[array_search($fix, $fixes, true)]['id'] = $a['id'];
                        unset($free[$f], $unpaired[$u]);
                        break;
                    }
                }
            }
            if ($unpaired !== [] && count($unpaired) === count($free) && ($remove === [] && ($out['add'] ?? []) === [])) {
                foreach (array_values($unpaired) as $i => $fix) {
                    $fixes[array_search($fix, $fixes, true)]['id'] = array_values($free)[$i]['id'];
                }
            }
            foreach ($fixes as $fix) {
                if (!SceneMatcher::usable($fix)) {
                    continue; // a correction with no narration would erase the scene; the problem stays reported instead
                }
                foreach ($scenes as $k => $s) {
                    if ($s['id'] === ($fix['id'] ?? null)) {
                        $scenes[$k] = $this->normalize($fix, $s, $s['id']);
                    }
                }
            }
            $scenes = array_values(array_filter($scenes, fn ($s) => !isset($remove[$s['id']])));
            foreach ((array) ($out['add'] ?? []) as $add) {
                $new = (array) ($add['scene'] ?? []);
                if ($new === []) {
                    continue;
                }
                // A new scene must not reuse an id a scene already has (the model sometimes copies "s2"); ids are renumbered after the repair rounds.
                $newId = (string) ($new['id'] ?? '');
                for ($k = count($scenes) + 1; $newId === '' || in_array($newId, array_column($scenes, 'id'), true); $k++) {
                    $newId = 'n' . $k;
                }
                $normalized = $this->normalize($new, [], $newId);
                $pos = count($scenes);
                foreach ($scenes as $k => $s) {
                    if ($s['id'] === ($add['after'] ?? null)) {
                        $pos = $k + 1;
                        break;
                    }
                }
                array_splice($scenes, $pos, 0, [$normalized]);
            }
        }
        $plan['scenes'] = $scenes;

        return $plan;
    }

    /** One JSON answer from the model; a reply that is not valid JSON is asked for once more. */
    /**
     * Gemini sometimes answers a scene request with the scenes themselves, a bare JSON list, or nests them under one wrapper key, instead of {"scenes":[...]}.
     * Every caller reads ['scenes'], so such a complete, valid reply used to look like "the model skipped scene N" and failed the whole plan. Only the shape is
     * normalised here: no scene is invented, dropped or reordered, and every later check still runs.
     *
     * @param array<mixed> $reply
     * @return array<mixed>
     */
    public static function normaliseReply(array $reply): array
    {
        $isSceneList = static fn ($v): bool => is_array($v) && $v !== [] && array_is_list($v)
            && count(array_filter($v, static fn ($x) => is_array($x) && (isset($x['number']) || isset($x['title']) || isset($x['narration'])))) === count($v);
        if (isset($reply['scenes'])) {
            return $reply;
        }
        if ($isSceneList($reply)) {
            return ['scenes' => $reply];
        }
        $lists = array_filter($reply, $isSceneList);
        if (count($lists) === 1) {
            return array_diff_key($reply, $lists) + ['scenes' => reset($lists)];
        }
        // One wrapper object holding the whole reply, e.g. {"plan": {"scenes": [...]}}.
        if (count($reply) === 1 && is_array($only = reset($reply)) && isset($only['scenes'])) {
            return $only;
        }

        return $reply;
    }
    private function ask(string $system, string $prompt, int $maxTokens, bool $salvage = false): array
    {
        // $salvage keeps the finished part of a reply that was cut off (closed locally, no extra call); the callers that opt in re-ask only for what is missing.
        $read = fn (string $reply): array => self::normaliseReply($salvage ? $this->extractJsonSalvaging($reply) : $this->extractJson($reply));
        try {
            return $read($this->completer->complete($system, $prompt, $maxTokens));
        } catch (RuntimeException $first) {
            if (!str_contains($first->getMessage(), 'not valid JSON')) {
                throw $first;
            }

            $retryPrompt = $prompt . "\nThe previous response was incomplete or malformed. Return one compact JSON object only, matching the requested schema; keep strings concise, add no markdown or commentary, and close every object and array.";

            try {
                return $read($this->completer->complete($system, $retryPrompt, $maxTokens));
            } catch (RuntimeException $second) {
                if (!str_contains($second->getMessage(), 'not valid JSON')) {
                    throw $second;
                }

                throw new RuntimeException(
                    'The AI provider returned malformed or incomplete JSON for the video plan twice. Please retry. If it persists, an administrator should check the configured model’s output capacity in AI & Intelligence → AI Providers.',
                    previous: $second,
                );
            }
        }
    }

    /** Expand compact scientific units so local TTS speaks full Indian English words naturally. */
    private function speakUnits(string $text): string
    {
        $map = [
            '/\b(\d+(?:\.\d+)?)\s*mg\b/' => '$1 milligrams',
            '/\b(\d+(?:\.\d+)?)\s*kg\b/' => '$1 kilograms',
            '/\b(\d+(?:\.\d+)?)\s*kcal\b/i' => '$1 kilocalories',
            '/\b(\d+(?:\.\d+)?)\s*m\/s\b/' => '$1 metres per second',
            '/\b(\d+(?:\.\d+)?)\s*km\/h\b/' => '$1 kilometres per hour',
        ];
        foreach ($map as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }

    /** @param list<array<string,mixed>> $scenes @return list<array<string,mixed>> */
    private function renumber(array $scenes): array
    {
        foreach (array_values($scenes) as $i => $s) {
            $scenes[$i]['id'] = 's' . ($i + 1);
        }

        return array_values($scenes);
    }

    /** Spoken text only. Kept for callers that clean narration they were handed. */
    public function cleanNarration(string $text): string
    {
        return Narration::clean($text);
    }

    /** Adds each scene's estimated seconds and the plan total, and keeps sentences and animation steps consistent with the narration. */
    public static function withTimings(array $plan): array
    {
        $total = 0;
        foreach ($plan['scenes'] as &$s) {
            $s['sentences'] = Narration::sentences((string) $s['narration']);
            $count = max(1, count($s['sentences']));
            if (isset($s['visual']['animation_sequence'])) {
                foreach ($s['visual']['animation_sequence'] as &$b) {
                    $b['at_sentence'] = max(1, min($count, (int) $b['at_sentence']));
                }
                unset($b);
            }
            $s['seconds'] = max(8, (int) round(Narration::seconds((string) $s['narration'])));
            $total += $s['seconds'];
        }
        unset($s);
        $plan['estimated_seconds'] = $total;

        return $plan;
    }
}
