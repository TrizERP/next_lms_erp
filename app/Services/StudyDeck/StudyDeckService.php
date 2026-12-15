<?php

namespace App\Services\StudyDeck;

use App\Services\PAL\Integration\ConceptImageSearchService;
use App\Services\QuestionGeneration\DragDrop\Contracts\DiagramImageStore;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\Story\StoryLessonGenerator;
use App\Services\StudyDeck\Story\StoryTemplate;

/**
 * Orchestrates the chapter -> classroom study deck pipeline:
 *
 *   load chapter, topics, concepts, intelligence, baseline, questions   (read-only)
 *   -> pick self-contained questions
 *   -> learning map                    (deterministic)
 *   -> stage 1: slide plan             (Claude)
 *   -> stage 2: slide content          (Claude, chunked)
 *   -> images: Openverse, licensed, downloaded, or drawn diagrams
 *   -> stage 3: interactions (hotspots, scenarios, reveals) where a concept earns one   (Claude)
 *   -> render to the .cover / .slide design-system markup
 *   -> validate
 *
 * It stores NOTHING. The caller decides what to do with a validated result
 * (the artisan command writes a review bundle; ContentGenerationService
 * persists to content_master). Intermediate artefacts are returned so a run can
 * be inspected.
 */
class StudyDeckService
{
    public function __construct(
        private readonly ConceptContextBuilder $contextBuilder,
        private readonly QuestionSelector $questionSelector,
        private readonly LearningPlanBuilder $learningPlan,
        private readonly SlidePlanner $planner,
        private readonly SlideContentGenerator $contentGenerator,
        private readonly ImagePlanner $imagePlanner,
        private readonly SlideHtmlRenderer $renderer,
        private readonly DeckValidator $validator,
        private readonly ActivityPlanner $activityPlanner = new ActivityPlanner(),
        private readonly ?InteractionPlanner $interactionPlanner = null,
        private readonly ?StoryLessonGenerator $story = null,
    ) {
    }

    public static function make(
        Completer $completer,
        DiagramImageStore $images,
        ?ConceptImageSearchService $search = null,
        ?\App\Domain\AI\Support\SupportsVisionAnalysis $pixelJudgeClient = null,
    ): self {
        $patterns = new H5pPatternSelector();
        // Generation waits for the picture search (the anonymous API takes 9-17 s); the Learn page keeps its short timeout.
        $search = ($search ?? app(ConceptImageSearchService::class))->forBatch();
        $imagePlanner = new ImagePlanner($search, $images, null, 2.0, new ImageRelevanceJudge($completer));
        // The Image Library's approved pictures, offered ahead of web results. Off unless image_library.use_in_decks is set.
        if (\App\Services\ImageLibrary\Integration\LibraryImageSearch::enabled()) {
            $imagePlanner
                ->withProviders(['library' => fn (string $q, int $n): array => app(\App\Services\ImageLibrary\Integration\LibraryImageSearch::class)->search($q, $n)])
                ->useProviders(['library']);
        }

        return new self(
            new ConceptContextBuilder(),
            new QuestionSelector(),
            new LearningPlanBuilder($patterns),
            new SlidePlanner($completer, $patterns),
            new SlideContentGenerator($completer),
            $imagePlanner,
            new SlideHtmlRenderer(),
            new DeckValidator(images: $imagePlanner),
            new ActivityPlanner($patterns),
            new InteractionPlanner($completer),
            // A story's scene pictures are also looked at (by the configured vision-capable client, Gemini fallback by default) before they are kept.
            new StoryLessonGenerator($completer, (new ImagePlanner($search, $images, null, 1.0, new ImageRelevanceJudge($completer)))
                ->withPixelJudge(new Story\StoryPixelJudge($pixelJudgeClient ?? app(\App\Domain\AI\Support\GeminiClient::class)))
                ->withProviders([
                    'nasa' => fn (string $q, int $n): array => app(\App\Services\PAL\Integration\NasaImageSearch::class)->search($q, $n),
                    'pexels' => fn (string $q, int $n): array => app(\App\Services\PAL\Integration\PexelsImageSearch::class)->search($q, $n),
                ])),
        );
    }

    /**
     * @param callable(string $stage, string $message):void|null $progress
     * @param array<string,mixed> $options min_slides, max_slides, per_concept, allowed_forms, limits (max_practice, questions_per_slide, max_visuals: see SlidePlanner::limits)
     * @return array<string,mixed>
     */
    public function generate(int $chapterId, int $tenantId, array $options = [], ?callable $progress = null): array
    {
        $say = $progress ?? fn () => null;

        $say('load', 'Loading chapter data (read-only)');
        $raw = $this->contextBuilder->load($chapterId, $tenantId);
        if (trim($raw['ground_truth']) === '') {
            throw new \RuntimeException('Chapter ' . $chapterId . ' has no ground-truth text (document_extractions.md_content); refusing to generate.');
        }

        return $this->fromRaw($raw, $options, $say);
    }

    /**
     * replay() for a chapter: read its rows (read-only), then rebuild the deck from a bundle's saved model output.
     *
     * @param array<string,mixed> $saved see replay()
     * @param array<string,mixed> $options as generate()
     * @return array<string,mixed> as fromRaw()
     */
    public function replayChapter(int $chapterId, int $tenantId, array $saved, array $options = [], ?callable $progress = null): array
    {
        $say = $progress ?? fn () => null;

        $say('load', 'Loading chapter data (read-only)');
        $raw = $this->contextBuilder->load($chapterId, $tenantId);

        return $this->replay($raw, $saved, $options, $say);
    }

    /**
     * The same pipeline from already-loaded rows - used by tests and replays.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public function fromRaw(array $raw, array $options = [], ?callable $progress = null): array
    {
        $say = $progress ?? fn () => null;

        // The story template (Study Deck V3): the same pipeline stages, with the story planner and writer in place of the slide planner.
        if (($options['template'] ?? null) === StoryTemplate::KEY) {
            return $this->fromRawStory($raw, $options, $say);
        }

        [$context, $selection, $eligible, $map] = $this->prepare($raw, $options, $say);

        $say('plan', 'Stage 1: planning slides with the model');
        try {
            $plan = $this->planner->plan($context, $map, $eligible);
        } catch (\RuntimeException $e) {
            $dir = (string) ($options['rejected_replies_dir'] ?? storage_path('app/study-deck/chapter-' . (int) $raw['chapter']['id']));
            @mkdir($dir, 0775, true);
            file_put_contents($dir . '/rejected-plan-replies.json', json_encode($this->planner->replies, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            throw new \RuntimeException($e->getMessage() . "\n(raw replies saved to $dir/rejected-plan-replies.json)", 0, $e);
        }
        // The method the deck was planned for travels with the plan, so the later stages and the saved bundle know it.
        if (!empty($map['teaching_method'])) {
            $plan['teaching_method'] = $map['teaching_method'];
        }
        if (!empty($map['workflow'])) {
            $plan['workflow'] = $map['workflow'];
        }
        $say('plan', count($plan['slides']) . ' slides planned');
        if ($this->planner->repairs !== []) {
            $say('plan', 'Fixed in code, without asking the model again: ' . implode('; ', array_unique($this->planner->repairs)) . '.');
        }

        $say('content', 'Stage 2: writing slide content with the model');
        $content = $this->contentGenerator->groundedIn($eligible)->generate($context, $map, $plan, fn ($done, $total) => $say('content', "$done/$total slides written"));

        $say('images', 'Finding openly licensed images');
        // Pictures are the optional part of the budget: the search runs until the target time less what the interactions and checks
        // still need, but always long enough for a few real searches. What it did not reach falls to the textbook picture, a stored
        // one or a drawn diagram, as the ladder below already does for a slide with no suitable photograph. Nothing is invented.
        // Under the fast picture policy the stage has its own budget (one for the whole stage), so the run's target does not shorten it again.
        $fast = is_array($options['fast_images'] ?? null) ? $options['fast_images'] : null;
        // The pilot's staged workflow (only ever present for the pilot chapters / school 1) asks for real photographs: Commons is searched too and a
        // missing photograph is left missing, not replaced by a diagram. Every other deck keeps the ladder as it was, and so does a workflow whose
        // subject profile says its pictures are diagrams (Mathematics, English: a coordinate grid or a word diagram has no photograph).
        $this->imagePlanner->photosFirst(!empty($map['workflow']) && ($map['workflow']['images'] ?? 'photographs') !== 'diagrams');
        if ($fast !== null) {
            $this->imagePlanner->withFastPolicy($fast + ['tenant' => (int) ($options['tenant'] ?? 0), 'scope' => 't' . (int) ($options['tenant'] ?? 0)]);
        }
        $target = $fast !== null ? 0.0 : (float) ($options['target_seconds'] ?? 0);
        if ($target > 0) {
            $this->imagePlanner->withDeadline(max(microtime(true) + 8, (float) ($options['started_at'] ?? microtime(true)) + $target - 20));
        }
        $images = $this->imagePlanner->plan($plan['slides'], $content, function ($n, $r) use ($say) {
            $say('images', isset($r['missing']) ? "slide $n: none ({$r['missing']})" : "slide $n: " . (($r['type'] ?? 'photo') === 'diagram' ? 'drawn diagram' : $r['licence']));
        });
        if ($target > 0) {
            $this->imagePlanner->withDeadline(null);
        }
        if ($fast !== null && $this->imagePlanner->fastReport !== []) {
            $r = $this->imagePlanner->fastReport;
            $say('images', sprintf('picture stage: %d reused, %d first acceptable, %d textbook, %d drawn, %d without a picture, in %s s%s', $r['reused'], $r['first_acceptable'], $r['textbook'], $r['diagram'], $r['missing'], $r['seconds'], $r['deadline_reached'] ? ' (time limit reached)' : ''));
        }
        if (!empty($map['limits']['require_every_slide_image'])) {
            $images = $this->imagePlanner->fillMissingWithDiagrams($plan['slides'], $map, $images, function ($n) use ($say) {
                $say('images', "slide $n: generated fallback diagram");
            });
        }

        $say('interact', 'Stage 3: deciding which slides earn an interaction');
        $interactions = $this->interactionPlanner?->groundedIn($eligible)->plan($context, $map, $plan, $content, $images, fn ($found, $total) => $say('interact', "$found interaction(s) so far")) ?? [];

        return $this->finish($context, $selection, $eligible, $map, $plan, $content, $images, $interactions, $say);
    }

    /**
     * A story lesson: a story bible, then for every act a CHECKED skeleton and its written, illustrated story (see Story\StoryLessonGenerator),
     * assembled into the plan, slide content and interactions the existing renderer takes, and judged by the existing validator in its story
     * mode. Nothing is stored: the caller (the artisan command, then the store workflow) decides that after review.
     *
     * @param array<string,mixed> $raw ConceptContextBuilder::load()
     * @param array<string,mixed> $options as generate(), plus story_config (StoryTemplate::resolve()['config'], default: the school's)
     * @return array<string,mixed> as fromRaw(), plus `story` (the bible, the notes and the checked skeletons)
     */
    private function fromRawStory(array $raw, array $options, callable $say): array
    {
        if ($this->story === null) {
            throw new \RuntimeException('This service was built without a story generator.');
        }
        // A story is not practice: no bank question is offered, and the teaching method shapes the story rather than a slide sequence.
        $options['per_concept'] = 0;
        [$context, $selection, $eligible, $map] = $this->prepare($raw, $options, $say);
        $method = $map['teaching_method'] ?? null;
        unset($map['teaching_method']);
        $config = $options['story_config'] ?? StoryTemplate::resolve((int) ($raw['chapter']['sub_institute_id'] ?? $options['tenant'] ?? 1))['config'];

        // Picture coverage (a run that asks for it): every scene and ending ends with a picture of its own, by the ladder in StoryPictureCover.
        $cover = null;
        $pictureDeadline = null;
        if (!empty($options['image_coverage'])) {
            $config['image_coverage'] = true;
            $config['images'] = [0, max(60, (int) ($config['images'][1] ?? 10))];   // a main picture per scene and ending, and room for supporting ones
            $pictureDeadline = microtime(true) + max(1, (float) ($options['story_picture_seconds'] ?? 120));
            $this->story->writer->setDeadline($pictureDeadline);
            $cover = $this->story->enableCoverage(
                new Story\StoryImageLibrary($options['image_library'] ?? null),
                !empty($options['ai_scene_art']) ? new Story\SceneIllustrator(null, (int) ($options['ai_scene_max'] ?? 60), 'gemini image model', 90, $options['tenant'] ?? null) : null,
                !empty($options['allow_placeholder'])
            );
            // Preload optional topic-matched pictures. An empty pool must not block the scene-specific related/topic search ladder below;
            // Gemini illustrations remain available as a later checked fallback.
            if ($cover !== null) {
                $chapterRow = (array) ($context['chapter'] ?? []);
                $chapterName = (string) ($chapterRow['chapter_name'] ?? $chapterRow['name'] ?? '');
                $topicQueries = array_map(fn ($topic) => (string) ($topic['name'] ?? ''), (array) ($context['topics'] ?? []));
                $conceptQueries = array_map(fn ($concept) => (string) ($concept['name'] ?? ''), array_slice((array) ($context['concepts'] ?? []), 0, 8));
                $generic = $cover->prepareGenericPool([
                    'chapter' => $chapterName,
                    'subject' => (string) ($chapterRow['subject_name'] ?? ''),
                    'generic_queries' => array_values(array_unique(array_filter(array_merge($topicQueries, [$chapterName], $conceptQueries)))),
                ], 4, $pictureDeadline);
                $say('pictures', 'Generic educational pictures ready: ' . $generic);
            }
            $say('pictures', 'Picture coverage on: exact, related, chapter-topic, textbook, reused, AI-generated when enabled, topic-matched fallback and an explicitly enabled placeholder');
        }
        $methodKey = is_string($method) ? $method : (isset($method['key']) ? (string) $method['key'] : null);
        // The pro Branching Scenario format (explore, decide, see the consequence) for the chapters config/study_deck_pro_branching.php names.
        // Every other chapter, and any run that hands in a finished story, takes the story path below exactly as before.
        if (!isset($options['story_prebuilt']) && Branching\Pro\ProScenarioGate::applies((array) ($raw['chapter'] ?? []))) {
            return $this->fromRawPro($context, $selection, $map, $config, $method, $methodKey, $options, $say, $pictureDeadline, $cover !== null);
        }
        if (isset($options['story_prebuilt'])) {
            // A finished story handed in (a bundle from an earlier run): its text is not written again.
            $story = StoryLessonGenerator::prebuilt($map, $config, $options['story_prebuilt']);
            $say('story', 'Using the finished story of an earlier run (' . count($story['acts']) . ' acts); no text is rewritten');
        } else {
            $story = $this->story->generate($context, $map, $config, $methodKey, $say, $options['story_checkpoint_dir'] ?? null);
        }
        $pictureReport = null;
        if ((float) ($options['picture_seconds'] ?? 0) > 0) {
            // The picture pass: the best relevant pictures for the scenes that have none, within a time budget, without touching any text.
            $pass = $this->story->repicture($context, $map, $config, $methodKey, $story, (float) $options['picture_seconds'], $say, ['plan' => $options['picture_plan'] ?? [], 'misses' => $options['picture_misses'] ?? [], 'curated' => $options['picture_curated'] ?? [], 'curated_only' => (bool) ($options['picture_curated_only'] ?? false)]);
            $story = $pass['story'];
            $story['notes'] = array_merge($story['notes'] ?? [], array_map(fn ($n) => 'Pictures: ' . $n, $pass['notes']));
            $pictureReport = ['report' => $pass['report'], 'plan' => $pass['plan'], 'misses' => $pass['misses']];
        }
        if ($cover !== null) {
            // Whichever way the acts were built (written now, kept from an earlier run, handed in), none leaves here with a bare scene.
            $this->story->writer->useMap($map);
            foreach ($story['acts'] as $ai => $a) {
                $coverNotes = [];
                $story['acts'][$ai]['interaction'] = $this->story->writer->coverInteraction($a['interaction'], $context, $a['act'], $config, $coverNotes, $pictureDeadline);
                $story['notes'] = array_merge($story['notes'] ?? [], array_map(fn ($n) => 'Pictures: ' . $n, $coverNotes));
            }
            $cover->library()->save();
        }
        $this->story->writer->setDeadline(null);
        ['plan' => $plan, 'content' => $content, 'images' => $images, 'interactions' => $interactions] = StoryLessonGenerator::assemble($context, $map, $story);
        $say('plan', count($plan['slides']) . ' slides assembled (' . count($story['acts']) . ' story acts)');

        $map['story_mode'] = true;
        $map['story_config'] = $config;
        $map['target_slides'] = ['min' => 3, 'max' => count($plan['slides']) + 4];
        $result = $this->finish($context, $selection, [], $map, $plan, $content, $images, $interactions, $say);
        if ($method !== null) {
            $key = is_string($method) ? $method : (string) ($method['key'] ?? '');
            $result['report']['teaching_method'] = ['key' => $key, 'followed' => true, 'errors' => [], 'applied_to' => 'the story'];
        }
        if ($pictureReport !== null) {
            $result['pictures'] = $pictureReport;
        }
        if ($cover !== null) {
            $ai = $cover->illustrator();
            $result['picture_coverage'] = [
                'given_by_the_ladder' => $cover->given, 'searches_made' => $cover->searches, 'search_failures' => $cover->searchFailures, 'problems' => $cover->problems, 'log' => $cover->log,
                'ai_scene_art' => $ai === null ? ['enabled' => false] : ['enabled' => true, 'made' => $ai->made, 'failed' => $ai->failed, 'unavailable' => $ai->unavailable, 'last_error' => $ai->lastError],
                'library_pictures' => $cover->library()->count(),
                'summary' => Story\StoryPictureCover::summarise(array_map(fn ($a) => $a['interaction'], $story['acts'])),
            ];
        }
        $result['story'] = ['template' => StoryTemplate::KEY, 'version' => (int) $config['version'], 'bible' => $story['bible'], 'notes' => $story['notes'],
            'acts' => array_map(fn ($a) => ['key' => $a['act']['key'], 'title' => $a['act']['title'], 'kind' => $a['act']['kind'], 'required_concept_ids' => $a['act']['required_ids'], 'skeleton' => $a['skeleton']], $story['acts'])];

        return $result;
    }

    /**
     * The pro Branching Scenario: the same pipeline stages as a story lesson (context, words, pictures, render, validate), with the
     * explore / decide / outcome / watch slides of Branching\Pro in place of the story acts. Nothing is stored.
     *
     * @param array<string,mixed> $context ConceptContextBuilder::assemble()
     * @param array<string,mixed> $selection
     * @param array<string,mixed> $map LearningPlanBuilder::build() (without the teaching method)
     * @param array<string,mixed> $config StoryTemplate::resolve()['config']
     * @param array<string,mixed> $options
     * @return array<string,mixed> as fromRaw(), plus `story` (the format, its acts and notes)
     */
    private function fromRawPro(array $context, array $selection, array $map, array $config, mixed $method, ?string $methodKey, array $options, callable $say, ?float $pictureDeadline, bool $pictures): array
    {
        $say('story', 'Branching Scenario in the explore / decide / outcome format (Std 8 Science Chapter 1 rollout)');
        $this->story->writer->useMap($map);
        $planner = $this->story->imagePlanner();
        // Photographs first: Wikimedia Commons is searched directly too, so a scene about ploughing or irrigation finds its own photograph
        // instead of falling back to a generic picture of the subject. Only this format asks for it.
        $planner?->photosFirst(true);
        // The picture check fails closed: when it cannot run (a spent AI quota) it approves nothing and every scene would get a generic picture.
        // Then the text relevance review decides alone, and the run says so.
        $status = $planner?->verificationStatus();
        if ($status !== null && empty($status['available'])) {
            $planner->withoutPixelJudge();
            $say('pictures', 'The picture check is unavailable (' . $status['reason'] . '); photographs are chosen by the text relevance review only, not by looking at the picture.');
        }
        // One picture for every slide drawn over one (45 for a chapter of nine parts): the story's two-minute picture budget is far too short for
        // that, and a scene that runs out of time gets a generic picture. This format gets time to search for each scene.
        $pictureDeadline = $pictures ? microtime(true) + max(60.0, (float) ($options['pro_picture_seconds'] ?? 1800)) : null;
        $this->story->writer->setDeadline($pictureDeadline);
        // A picture for every slide that is drawn over one: the story picture ladder (search, textbook, reused, generated, topic diagram).
        $fetch = !$pictures ? null : function (array $nodes, array $act, array &$notes) use ($context, $config, $pictureDeadline): array {
            $given = $this->story->writer->coverInteraction(['nodes' => $nodes], $context, $act, $config, $notes, $pictureDeadline);

            return $given['nodes'];
        };
        // The lesson's length limit (config study_deck_pro_branching.max_slides): topics are grouped into as many parts as fit under it.
        $maxSlides = (int) config('study_deck_pro_branching.max_slides', 0) ?: null;
        $builder = new Branching\Pro\ProScenarioBuilder(
            new Branching\Pro\ProScenarioWriter($this->story->completer()),
            $fetch,
            $planner === null ? null : fn (array $spec): array => $planner->diagram($spec),
            $maxSlides
        );
        $built = $builder->build($context, $map, $config, $methodKey, $say, $options['story_checkpoint_dir'] ?? null);
        $this->story->writer->setDeadline(null);
        $say('plan', count($built['plan']['slides']) . ' slides assembled (' . count($built['acts']) . ' parts)');

        $map['story_mode'] = true;
        $map['pro_mode'] = true;
        $map['pro_max_slides'] = $maxSlides;
        $map['story_config'] = $config;
        $map['target_slides'] = ['min' => 3, 'max' => count($built['plan']['slides']) + 4];
        $result = $this->finish($context, $selection, [], $map, $built['plan'], $built['content'], $built['images'], $built['interactions'], $say);
        if ($method !== null) {
            $key = is_string($method) ? $method : (string) ($method['key'] ?? '');
            $result['report']['teaching_method'] = ['key' => $key, 'followed' => true, 'errors' => [], 'applied_to' => 'the scenario'];
        }
        $result['story'] = ['template' => 'branching_scenario_pro', 'version' => 1, 'acts' => $built['acts'], 'notes' => $built['notes']];

        return $result;
    }

    /**
     * Render and validate AGAIN what an earlier run wrote, with no model call and no image search.
     *
     * For when the code after the model changed (a validator rule, the renderer) and the saved plan, slide text,
     * pictures and interactions of a review bundle are still good: the deck is rebuilt from those files and judged by
     * the current rules, so a fix does not cost another hour of generation. The chapter rows are read again, so the
     * deck is held to what the school data says now.
     *
     * @param array<string,mixed> $raw ConceptContextBuilder::load()
     * @param array{plan:array<string,mixed>,content:array<int,array<string,mixed>>,images:array<int,array<string,mixed>>,interactions:array<int,array<string,mixed>>} $saved the bundle plan.json, slides.json, images.json and interactions.json
     * @param array<string,mixed> $options as generate(), plus recheck_images: hold the photographs to the picture rules again; image_overrides: {spec, base} the chosen pictures to swap in (see ImageOverrides)
     * @return array<string,mixed> as fromRaw()
     */
    public function replay(array $raw, array $saved, array $options = [], ?callable $progress = null): array
    {
        $say = $progress ?? fn () => null;

        [$context, $selection, $eligible, $map] = $this->prepare($raw, $options, $say);

        $images = $saved['images'];
        if (!empty($options['recheck_images'])) {
            $say('images', 'Holding the chosen photographs to the picture rules again');
            $images = $this->imagePlanner->recheck($saved['plan']['slides'], $images, fn ($n, $r) => $say('images', "slide $n: photograph replaced (" . ($r['photo_missing'] ?? $r['missing'] ?? '') . ')'));
        }

        if (!empty($options['redraw_diagrams'])) {
            $say('images', 'Drawing the diagrams again in the current look');
            $images = $this->imagePlanner->redraw($saved['plan']['slides'], $images);
        }

        // Pictures a person chose (see ImageOverrides): swapped in after the saved ones, with the hotspots moved to match.
        $plan = $saved['plan'];
        $interactions = $saved['interactions'];
        if (!empty($options['image_overrides']['spec'])) {
            $say('images', 'Swapping in the chosen pictures');
            [$plan, $images, $interactions] = (new ImageOverrides($this->imagePlanner))->apply(
                (array) $options['image_overrides']['spec'], $plan, $images, $interactions, $say, (string) ($options['image_overrides']['base'] ?? '')
            );
        }

        $content = $this->contentGenerator->finalize($map, $plan, $saved['content']);

        return $this->finish($context, $selection, $eligible, $map, $plan, $content, $images, $interactions, $say);
    }

    /**
     * The part of a run that needs no model: context, the questions the deck may use, the learning map.
     *
     * @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<int,array<int,array<string,mixed>>>,3:array<string,mixed>}
     */
    private function prepare(array $raw, array $options, callable $say): array
    {
        $context = $this->contextBuilder->assemble($raw);
        // The chapter's own textbook pictures, a fallback AFTER the web search found nothing suitable (none configured: nothing changes).
        $textbook = TextbookImages::fromConfig();
        $this->imagePlanner->withTextbookImages($textbook, (int) ($raw['chapter']['id'] ?? 0));
        $this->story?->withTextbookImages($textbook, (int) ($raw['chapter']['id'] ?? 0));
        $say('context', sprintf('%d topics, %d concepts, %d without intelligence', count($context['topics']), count($context['concepts']), count($context['unmatched_concepts'])));

        $selection = $this->questionSelector->select(
            (array) $raw['questions'],
            (int) ($options['per_concept'] ?? 4),
            $options['allowed_forms'] ?? ['mcq', 'true_false', 'very_short_answer', 'short_answer']
        );
        $eligible = $selection['eligible'];
        $say('questions', sprintf('%d questions considered, %d excluded as not self-contained or unusable', count((array) $raw['questions']), count($selection['excluded'])));

        $map = $this->learningPlan->build($context, $eligible, (int) ($options['min_slides'] ?? 30), (int) ($options['max_slides'] ?? 35), (array) ($options['limits'] ?? []), $options['teaching_method'] ?? null);
        if (!empty($options['require_every_slide_image'])) {
            $map['limits']['require_every_slide_image'] = 1;
        }
        // Opt-in and chapter-scoped (PedagogicalWorkflow): absent for every other run, so those prompts do not change.
        if (!empty($options['workflow'])) {
            $map['workflow'] = $options['workflow'];
        }
        $say('map', 'Learning map built' . ($map['warnings'] ? ' (' . count($map['warnings']) . ' warning(s))' : ''));

        return [$context, $selection, $eligible, $map];
    }

    /**
     * The part of a run after the model: place the practice, render the design-system markup, validate.
     *
     * @return array<string,mixed> as fromRaw()
     */
    private function finish(array $context, array $selection, array $eligible, array $map, array $plan, array $content, array $images, array $interactions, callable $say): array
    {
        $activities = $this->activities($context, $map, $plan, $content, $eligible);
        $plan = $this->dropUnjustifiedPatterns($plan, $activities, $map, $eligible);
        $say('activities', array_sum(array_map('count', $activities)) . ' practice question(s) placed, '
            . count(array_filter($interactions, fn ($d) => $d['interaction'] !== null)) . ' interaction(s)');

        $rendered = $this->renderer->render($context, $map, $plan, $content, $images, $eligible, $activities, $interactions);
        $report = $this->validator->validate($context, $map, $eligible, $rendered, $selection['flagged'] ?? []);
        // A deck made for a teaching method must still follow it after every later stage.
        if (!empty($map['teaching_method'])) {
            $methodErrors = TeachingMethodProfile::planErrors($map['teaching_method'], $plan['slides']);
            // ...and what was actually WRITTEN must show the method's sequence (predictions and evidence; materials, steps and recording), not only the slide types.
            $texts = [];
            foreach ($plan['slides'] as $i => $s) {
                $n = $s['n'] ?? ($i + 1);
                $texts[] = (string) json_encode([$content[$n] ?? ($content[$i] ?? null), $interactions[$n] ?? ($interactions[$i] ?? null)], JSON_UNESCAPED_UNICODE);
            }
            $methodErrors = array_merge($methodErrors, TeachingMethodProfile::contentErrors($map['teaching_method'], $texts));
            $report['teaching_method'] = ['key' => $map['teaching_method'], 'followed' => $methodErrors === [], 'errors' => $methodErrors];
            if ($methodErrors) {
                $report['ok'] = false;
                $report['errors'] = array_merge($report['errors'], $methodErrors);
            }
        }
        // The pilot's staged workflow: what was checked, from the deck itself. The rules already ran in the validator (and failed the deck on a
        // breach); this records the result so a run is never described as following a workflow that was not validated.
        if (!empty($rendered['deck']['workflow'])) {
            $report['workflow'] = $rendered['deck']['workflow']['validation'];
            if (empty($report['workflow']['outcomes_checked']) && !empty($rendered['deck']['workflow']['outcomes_note'])) {
                $report['warnings'][] = (string) $rendered['deck']['workflow']['outcomes_note'];
            }
        }
        $say('validate', $report['ok'] ? 'Validation passed' : count($report['errors']) . ' validation error(s)');

        return [
            'context' => $context,
            'selection' => $selection,
            'map' => $map,
            'plan' => $plan,
            'content' => $content,
            'images' => $images,
            'activities' => $activities,
            'interactions' => $interactions,
            'html' => $rendered['html'],
            'deck' => $rendered['deck'],
            'report' => $report,
        ];
    }

    /**
     * A pattern is recorded on a slide only if an activity on it really takes that shape.
     *
     * Branching is for a real decision, never to make a slide look more interactive; matching,
     * drag-and-drop, true/false and the rest need a question of that form, and the bank may have
     * none for the concept. When the planner chose a pattern nothing realises, it is DROPPED and
     * the reason kept (`pattern_dropped`), so the deck neither claims a pattern the learner never
     * meets nor fails over a label. `course_presentation` is the slide-by-slide progression the
     * player itself provides, so it needs no activity.
     *
     * @return array<string,mixed> the plan with unrealised patterns removed
     */
    private function dropUnjustifiedPatterns(array $plan, array $activities, array $map, array $eligible): array
    {
        $byId = [];
        foreach ($eligible as $list) {
            foreach ($list as $q) {
                $byId[$q['id']] = $q;
            }
        }

        foreach ($plan['slides'] as $i => $slide) {
            $type = $slide['h5p_pattern']['type'] ?? null;
            if ($type === null || $type === 'course_presentation') {
                continue;
            }
            if (array_filter($activities[$slide['n']] ?? [], fn ($a) => ($a['pattern'] ?? null) === $type)) {
                continue;
            }

            $reason = $type === 'branching'
                ? $this->activityPlanner->branchingEligible($slide, array_map(fn ($id) => $byId[$id], $slide['question_ids']), $map['concepts'])['reason']
                : 'no question on this slide can be asked this way (the bank has no question of the form it needs for these concepts)';
            $plan['slides'][$i]['pattern_dropped'] = ['type' => $type, 'reason' => $reason];
            $plan['slides'][$i]['h5p_pattern'] = null;
        }

        return $plan;
    }

    /**
     * How each placed practice question is played, per slide. Specs only: nothing is converted or
     * stored. A slide the bank gave nothing to gets a discussion prompt (SlideHtmlRenderer), not a quiz.
     *
     * @return array<int,array<int,array<string,mixed>>> slide number => activity specs
     */
    private function activities(array $context, array $map, array $plan, array $content, array $eligible): array
    {
        $byId = [];
        foreach ($eligible as $list) {
            foreach ($list as $q) {
                $byId[$q['id']] = $q;
            }
        }
        $level = preg_match('/\d+/', (string) $context['chapter']['standard_name'], $m) ? (int) $m[0] : null;

        $out = [];
        foreach ($plan['slides'] as $slide) {
            $n = $slide['n'];
            $questions = array_map(fn ($id) => $byId[$id], $slide['question_ids']);
            $acts = $this->activityPlanner->plan($slide, $questions, $map['concepts'], $level);

            $out[$n] = $acts;
        }

        return $out;
    }
}
