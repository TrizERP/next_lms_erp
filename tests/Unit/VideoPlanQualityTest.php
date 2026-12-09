<?php

namespace Tests\Unit;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\PlanValidator;
use App\Http\Controllers\api\lms\VideoGenerationController;
use App\Models\lms\VideoProject;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\FactVerifier;
use Tests\TestCase;

/** Plan quality rules: dynamic narration, subject guidance, calculation checks, visual limits and the critical-error gate. */
class VideoPlanQualityTest extends TestCase
{
    private function generator(): PlanGenerator
    {
        return new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
    }

    private function scene(array $over = []): array
    {
        return array_replace_recursive([
            'id' => 's1', 'title' => 'T', 'concept_ids' => [], 'outcome_codes' => [], 'source_refs' => [],
            'narration' => 'We add the two numbers together to find the total. Twelve times three is thirty six, so 12 × 3 = 36 is the answer.',
            'visual' => ['template' => 'process_flow', 'description' => 'Numbers combine', 'animation_sequence' => [['at_sentence' => 1, 'action' => 'Numbers join'], ['at_sentence' => 2, 'action' => 'Total appears']], 'params' => ['steps' => ['Add', 'Check']]],
            'on_screen_text' => ['12 × 3 = 36'],
        ], $over);
    }

    public function test_correct_arithmetic_passes_and_wrong_arithmetic_is_an_error(): void
    {
        $v = new PlanValidator();
        $this->assertSame([], $v->mathIssues([$this->scene()]));

        $bad = $this->scene(['on_screen_text' => ['12 × 3 = 38']]);
        $issues = $v->mathIssues([$bad]);
        $this->assertCount(1, $issues);
        $this->assertSame('math_error', $issues[0]['code']);
        $this->assertSame('error', $issues[0]['severity']);
        $this->assertStringContainsString('36', $issues[0]['message']);
    }

    public function test_order_of_operations_and_thousands_separators_are_respected(): void
    {
        $v = new PlanValidator();
        $this->assertSame([], $v->mathIssues([$this->scene(['on_screen_text' => ['2 + 3 × 4 = 14', '1,200 / 4 = 300', '10 / 4 = 2.5']])]));
        $this->assertCount(1, $v->mathIssues([$this->scene(['on_screen_text' => ['2 + 3 × 4 = 20']])]));
        // Not arithmetic: units between the numbers, or a division by zero, are left alone.
        $this->assertSame([], $v->mathIssues([$this->scene(['on_screen_text' => ['5 m / 2 s = speed', '4 / 0 = 7']])]));
    }

    public function test_narration_budget_grows_with_concept_difficulty_and_follows_the_choices(): void
    {
        $g = $this->generator();
        $easy = $g->narrationBudget([['difficulty' => 'Easy']], 'animated_illustration', 15, ['videoType' => 'full_chapter', 'durationMode' => 'auto']);
        $hard = $g->narrationBudget([['difficulty' => 'Hard'], ['difficulty' => 'Hard']], 'animated_illustration', 15, ['videoType' => 'full_chapter', 'durationMode' => 'auto']);
        $this->assertGreaterThan($easy['max_sentences'], $hard['max_sentences']);
        $this->assertGreaterThan($easy['max_words'], $hard['max_words']);

        $quick = $g->narrationBudget([['difficulty' => 'Hard']], 'animated_illustration', 15, ['videoType' => 'quick_revision', 'durationMode' => 'concise']);
        $this->assertLessThan($g->narrationBudget([['difficulty' => 'Hard']], 'animated_illustration', 15, [])['max_sentences'], $quick['max_sentences']);

        $check = $g->narrationBudget([], 'knowledge_check', 15, []);
        $this->assertSame(4, $check['max_sentences']);
        $this->assertLessThanOrEqual(280, $hard['max_words']);
    }

    public function test_the_scene_budget_is_kept_with_the_scene_and_the_long_description_is_cut_at_a_word(): void
    {
        $budget = ['min_sentences' => 4, 'max_sentences' => 7, 'max_words' => 120];
        $scene = $this->generator()->normalize([
            'narration' => 'One. Two. Three. Four.',
            'visual' => ['template' => 'process_flow', 'description' => str_repeat('alpha beta ', 120), 'animation_sequence' => [], 'params' => ['steps' => ['a', 'b']]],
        ], ['narration_budget' => $budget], 's1');
        $this->assertSame($budget, $scene['narration_budget']);
        $this->assertLessThanOrEqual(700, mb_strlen($scene['visual']['description']));
        $this->assertMatchesRegularExpression('/(alpha|beta)$/', $scene['visual']['description']);
    }

    public function test_a_scene_over_its_budget_words_is_flagged_and_a_legacy_scene_keeps_the_old_limit(): void
    {
        $words = implode(' ', array_fill(0, 60, 'word')) . '. ' . implode(' ', array_fill(0, 60, 'more')) . '.';
        $brief = ['concepts' => [], 'outcomes' => [], 'textbook' => '', 'evidence_text' => '', 'level' => ['avg_sentence_words' => 15], 'grade' => 7];
        $budgeted = (new PlanValidator())->validate(['scenes' => [$this->scene(['narration' => $words, 'narration_budget' => ['min_sentences' => 2, 'max_sentences' => 3, 'max_words' => 100]])]], $brief);
        $legacy = (new PlanValidator())->validate(['scenes' => [$this->scene(['narration' => $words])]], $brief);
        $this->assertContains('timing', array_column($budgeted['issues'], 'code'));
        $this->assertNotContains('timing', array_column($legacy['issues'], 'code'));
    }

    public function test_slide_style_cues_unspoken_labels_and_crowded_lists_only_warn(): void
    {
        $scene = $this->scene([
            'visual' => ['template' => 'labeled_diagram', 'animation_sequence' => [['at_sentence' => 1, 'action' => 'Show a slide']], 'params' => ['subject' => 'Leaf', 'parts' => [['label' => 'Stomata', 'note' => 'pores']], 'extra' => ['1', '2', '3', '4', '5', '6', '7']]],
        ]);
        $issues = (new PlanValidator())->visuals([$scene])['issues'];
        $codes = array_column($issues, 'code');
        $this->assertContains('weak_animation', $codes);
        $this->assertContains('unspoken_label', $codes);
        $this->assertContains('engine_limits', $codes);
        foreach ($issues as $i) {
            if (in_array($i['code'], ['weak_animation', 'unspoken_label', 'engine_limits'], true)) {
                $this->assertSame('warning', $i['severity']);
            }
        }
    }

    public function test_a_formula_symbol_with_no_explanation_is_reported(): void
    {
        $scene = $this->scene(['visual' => ['template' => 'equation_walkthrough', 'params' => ['expression' => 'F = m × a', 'terms' => [['label' => 'F', 'note' => 'force'], ['label' => 'm', 'note' => 'mass']]]]]);
        $this->assertContains('formula_terms', array_column((new PlanValidator())->visuals([$scene])['issues'], 'code'));
    }

    public function test_only_errors_are_critical(): void
    {
        $issues = [['code' => 'a', 'severity' => 'error'], ['code' => 'b', 'severity' => 'warning'], ['code' => 'c', 'severity' => 'info']];
        $this->assertSame([['code' => 'a', 'severity' => 'error']], PlanValidator::critical($issues));
    }

    public function test_too_many_scenes_is_an_error(): void
    {
        config(['video_generation.max_scenes' => 2]);
        $scenes = [$this->scene(['id' => 's1']), $this->scene(['id' => 's2']), $this->scene(['id' => 's3'])];
        $brief = ['concepts' => [], 'outcomes' => [], 'textbook' => '', 'evidence_text' => '', 'level' => ['avg_sentence_words' => 15], 'grade' => 7];
        $codes = array_column((new PlanValidator())->validate(['scenes' => $scenes], $brief)['issues'], 'code');
        $this->assertContains('too_many_scenes', $codes);
    }

    private function brief(array $over = []): array
    {
        return $over + ['concepts' => [], 'outcomes' => [], 'textbook' => '', 'evidence_text' => '', 'level' => ['avg_sentence_words' => 15, 'style' => 'Clear sentences.'], 'grade' => 7];
    }

    private function issues(array $scenes, array $brief = []): array
    {
        return (new PlanValidator())->validate(['scenes' => $scenes], $this->brief($brief))['issues'];
    }

    public function test_a_learning_outcome_no_scene_maps_to_is_a_critical_error_that_names_it(): void
    {
        $issues = $this->issues([$this->scene()], ['outcomes' => [['code' => 'LO9', 'text' => 'Explain how roots absorb water']]]);
        $hit = array_values(array_filter($issues, fn ($i) => $i['code'] === 'missing_outcome'));
        $this->assertCount(1, $hit);
        $this->assertSame('error', $hit[0]['severity']);
        $this->assertStringContainsString('Explain how roots absorb water', $hit[0]['message']);
        $this->assertNotSame([], PlanValidator::critical($issues));
        // Mapped, it is gone.
        $mapped = $this->issues([$this->scene(['outcome_codes' => ['LO9']])], ['outcomes' => [['code' => 'LO9', 'text' => 'x']]]);
        $this->assertNotContains('missing_outcome', array_column($mapped, 'code'));
    }

    public function test_sample_numbers_introduced_as_examples_are_not_flagged_but_unexplained_numbers_are(): void
    {
        $example = $this->scene(['narration' => 'Suppose a tank holds 250 litres of water today. We then use it step by step to see how the idea works out.']);
        $plain = $this->scene(['narration' => 'The tank holds 250 litres of water today. We then use it step by step to see how the idea works out.']);
        $this->assertNotContains('unsupported_number', array_column($this->issues([$example]), 'code'));
        $this->assertContains('unsupported_number', array_column($this->issues([$plain]), 'code'));
    }

    public function test_the_same_template_three_times_in_a_row_is_no_longer_a_problem(): void
    {
        $scenes = [$this->scene(['id' => 's1']), $this->scene(['id' => 's2']), $this->scene(['id' => 's3'])];
        $this->assertNotContains('monotony', array_column((new PlanValidator())->visuals($scenes)['issues'], 'code'));
    }

    public function test_the_number_of_knowledge_checks_follows_the_chapter_video_type_and_duration(): void
    {
        $g = $this->generator();
        $mk = fn (int $n, string $difficulty) => ['concepts' => array_fill(0, $n, ['difficulty' => $difficulty])];
        $small = $g->sceneRange($mk(3, 'Easy'), ['videoType' => 'full_chapter', 'durationMode' => 'auto']);
        $big = $g->sceneRange($mk(30, 'Easy'), ['videoType' => 'full_chapter', 'durationMode' => 'auto']);
        $hard = $g->sceneRange($mk(30, 'Hard'), ['videoType' => 'full_chapter', 'durationMode' => 'auto']);
        $quick = $g->sceneRange($mk(30, 'Easy'), ['videoType' => 'quick_revision', 'durationMode' => 'auto']);
        $deep = $g->sceneRange($mk(30, 'Easy'), ['videoType' => 'concept_deep_dive', 'durationMode' => 'auto']);
        $concise = $g->sceneRange($mk(30, 'Easy'), ['videoType' => 'full_chapter', 'durationMode' => 'concise']);

        $this->assertSame(0, $small['checks'], 'a very short video has none');
        $this->assertGreaterThan($small['checks'], $big['checks']);
        $this->assertGreaterThan($big['checks'], $hard['checks']);
        $this->assertLessThan($big['checks'], $quick['checks']);
        $this->assertGreaterThan($big['checks'], $deep['checks']);
        $this->assertLessThanOrEqual($big['checks'], $concise['checks']);
    }

    public function test_the_outline_prompt_states_the_exact_number_of_checks_and_has_no_three_in_a_row_rule(): void
    {
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn((new \ReflectionClass(VideoGenerationTest::class))->hasMethod('source') ? [] : []);
        $capture = new class implements Completer {
            public string $prompt = '';
            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->prompt = $prompt;

                return '{"title":"t","summary":"s","scenes":[]}';
            }
        };
        $brief = $this->brief(['concepts' => array_map(fn ($i) => ['id' => $i, 'topic' => 't', 'name' => 'n' . $i, 'definition' => 'd', 'difficulty' => 'Easy', 'evidence' => [], 'examples' => []], range(1, 30)), 'chapter' => 'C', 'subject' => 'Science', 'curriculum' => ['name' => 'x', 'excerpt' => ''], 'textbook' => 'T']);
        $gen = new PlanGenerator($capture, $loader);
        $expected = $gen->sceneRange($brief, ['videoType' => 'full_chapter', 'durationMode' => 'auto'])['checks'];
        try {
            (new \ReflectionMethod($gen, 'outline'))->invoke($gen, $brief, ['videoType' => 'full_chapter', 'durationMode' => 'auto', 'visualStyle' => 'hybrid_2d_3d']);
        } catch (\RuntimeException) {
            // the scripted reply has no scenes; only the prompt is under test
        }
        $this->assertStringContainsString("Insert exactly {$expected} short knowledge_check", $capture->prompt);
        $this->assertStringNotContainsString('three scenes in a row', $capture->prompt);
        $this->assertStringNotContainsString('interactive', $capture->prompt);
        $this->assertStringContainsString('never merge scenes that teach different concepts', $capture->prompt);
    }

    public function test_a_chapter_that_cannot_fit_the_scene_limit_is_reported_before_any_model_call(): void
    {
        config(['video_generation.max_scenes' => 3]);
        $test = new VideoGenerationTest('x');
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn((fn () => $this->source())->call($test));
        $completer = new class implements Completer {
            public int $calls = 0;
            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->calls++;

                return '{}';
            }
        };
        $chapter = (fn () => $this->chapter())->call($test);
        try {
            (new PlanGenerator($completer, $loader))->generate($chapter, ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'visualStyle' => 'hybrid_2d_3d']);
            $this->fail('expected the capacity error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('needs at least', $e->getMessage());
            $this->assertStringContainsString('nothing was dropped', $e->getMessage());
        }
        $this->assertSame(0, $completer->calls);
    }

    public function test_every_concept_keeps_room_to_be_explained_whatever_the_video_type(): void
    {
        $g = $this->generator();
        $four = array_fill(0, 4, ['difficulty' => 'Easy']);
        foreach ([['videoType' => 'quick_revision', 'durationMode' => 'concise'], ['videoType' => 'full_chapter'], ['videoType' => 'concept_deep_dive', 'durationMode' => 'detailed']] as $config) {
            $b = $g->narrationBudget($four, 'process_flow', 15, $config);
            $this->assertGreaterThanOrEqual(10, $b['min_sentences'], 'two sentences for each of four concepts, plus an opening and a takeaway');
            $this->assertGreaterThanOrEqual($b['min_sentences'], $b['max_sentences']);
        }
    }

    public function test_beats_keep_their_old_shape_and_gain_only_the_optional_fields_they_use(): void
    {
        $gen = $this->generator();
        $scene = $gen->normalize([
            'narration' => 'One thing happens here. Another thing happens there. A last thing follows.',
            'visual' => ['template' => 'process_flow', 'animation_sequence' => [
                ['at_sentence' => 1, 'action' => 'Plain beat'],
                ['at_sentence' => 2, 'action' => 'Named', 'items' => [1, '2', 2, -4, 'x', 99], 'reveal' => 'yes'],
                ['at_sentence' => 3, 'action' => 'Answer', 'reveal' => true],
            ], 'params' => ['steps' => ['a', 'b', 'c']]],
        ], [], 's1');
        $beats = $scene['visual']['animation_sequence'];
        $this->assertSame(['at_sentence' => 1, 'action' => 'Plain beat'], $beats[0]);
        $this->assertSame([1, 2], $beats[1]['items']);
        $this->assertArrayNotHasKey('reveal', $beats[1], 'only a real true marks a reveal');
        $this->assertTrue($beats[2]['reveal']);
    }

    public function test_item_numbers_are_checked_against_the_list_and_a_sequence_is_revealed_in_order(): void
    {
        $scene = $this->scene(['visual' => ['animation_sequence' => [['at_sentence' => 1, 'action' => 'Second step', 'items' => [2]], ['at_sentence' => 2, 'action' => 'First step', 'items' => [1]]], 'params' => ['steps' => ['a', 'b', 'c']]]]);
        $this->assertContains('item_order', array_column((new PlanValidator())->visuals([$scene])['issues'], 'code'));
        $over = $this->scene(['visual' => ['animation_sequence' => [['at_sentence' => 1, 'action' => 'Fifth', 'items' => [5]]], 'params' => ['steps' => ['a', 'b', 'c']]]]);
        $this->assertContains('bad_item', array_column((new PlanValidator())->visuals([$over])['issues'], 'code'));
        // Beats without items are never complained about.
        $this->assertNotContains('bad_item', array_column((new PlanValidator())->visuals([$this->scene()])['issues'], 'code'));
    }

    public function test_a_knowledge_check_must_give_thinking_time_a_marked_reveal_and_a_reason(): void
    {
        $check = fn (array $beats, array $params = []) => $this->scene([
            'narration' => 'Which part makes food? The options are roots, stem, leaf and flower. Think about it for a moment. The leaf makes food. The leaf holds the green pigment that traps light.',
            'visual' => ['template' => 'knowledge_check', 'animation_sequence' => $beats, 'params' => $params + ['question' => 'Which part makes food?', 'options' => ['Root', 'Stem', 'Leaf', 'Flower'], 'answer_index' => 2, 'explanation' => 'The leaf holds chlorophyll.']],
        ]);
        $codes = fn ($scene) => array_column((new PlanValidator())->visuals([$scene])['issues'], 'code');

        $good = $check([['at_sentence' => 1, 'action' => 'Question'], ['at_sentence' => 4, 'action' => 'Answer shown', 'reveal' => true]]);
        $this->assertNotContains('knowledge_check', $codes($good));
        $this->assertContains('knowledge_check', $codes($check([['at_sentence' => 1, 'action' => 'Question']])), 'no reveal marked');
        $this->assertContains('knowledge_check', $codes($check([['at_sentence' => 2, 'action' => 'Answer', 'reveal' => true]])), 'revealed before thinking time');
        $this->assertContains('knowledge_check', $codes($check([['at_sentence' => 4, 'action' => 'Answer', 'reveal' => true]], ['explanation' => ''])), 'no reason');
        $this->assertContains('bad_answer', $codes($check([['at_sentence' => 4, 'action' => 'Answer', 'reveal' => true]], ['answer_index' => 7])));
    }

    public function test_on_screen_text_is_kept_to_a_few_short_labels(): void
    {
        $many = $this->scene(['on_screen_text' => ['One', 'Two', 'Three', 'Four']]);
        $long = $this->scene(['on_screen_text' => ['This label is really a whole sentence that goes on']]);
        $this->assertContains('on_screen_text', array_column((new PlanValidator())->visuals([$many])['issues'], 'code'));
        $this->assertContains('on_screen_text', array_column((new PlanValidator())->visuals([$long])['issues'], 'code'));
        $this->assertNotContains('on_screen_text', array_column((new PlanValidator())->visuals([$this->scene()])['issues'], 'code'));
    }

    public function test_the_fact_check_prompt_follows_the_subject_and_standard(): void
    {
        $ask = function (string $subject) {
            $c = new class implements Completer {
                public string $system = '';
                public string $prompt = '';
                public function complete(string $system, string $prompt, int $maxTokens = 16000): string
                {
                    $this->system = $system;
                    $this->prompt = $prompt;

                    return '{"scenes":[]}';
                }
            };
            (new FactVerifier($c, new ChapterBrief()))->verify(['scenes' => [$this->scene()]], $this->brief(['subject' => $subject, 'grade' => 8, 'curriculum' => ['excerpt' => 'x']]));

            return $c;
        };
        $maths = $ask('Mathematics');
        $history = $ask('History');
        $this->assertStringContainsString('mathematics editor', $maths->system);
        $this->assertStringContainsString('recompute each step', $maths->prompt);
        $this->assertStringContainsString('history editor', $history->system);
        $this->assertStringContainsString('dates, names, places', $history->prompt);
        $this->assertStringNotContainsString('science editor', $maths->system);
        $this->assertStringContainsString('standard 8', $maths->prompt);
    }

    public function test_cached_work_is_tied_to_the_prompt_code(): void
    {
        $g = $this->generator();
        $fingerprint = (new \ReflectionMethod($g, 'codeFingerprint'))->invoke($g);
        $dir = dirname((new \ReflectionClass(PlanGenerator::class))->getFileName());
        $this->assertSame(md5(md5_file($dir . '/PlanGenerator.php') . md5_file($dir . '/PlanValidator.php') . md5_file($dir . '/FactVerifier.php')), $fingerprint);
    }

    public function test_the_approval_and_render_gate_stops_a_plan_with_unresolved_critical_errors(): void
    {
        $gate = new \ReflectionMethod(VideoGenerationController::class, 'criticalBlock');
        $controller = (new \ReflectionClass(VideoGenerationController::class))->newInstanceWithoutConstructor();
        $project = fn (array $plan) => (new VideoProject())->forceFill(['plan' => $plan]);

        $blocked = $gate->invoke($controller, $project(['validation' => ['blocking' => [['code' => 'missing_outcome', 'message' => 'Learning outcome LO9 is not mapped.']], 'can_approve' => false]]));
        $this->assertSame(422, $blocked->getStatusCode());
        $this->assertStringContainsString('LO9', $blocked->getData(true)['message']);
        // A plan written before this check, or a clean one, is not affected.
        $this->assertNull($gate->invoke($controller, $project(['scenes' => []])));
        $this->assertNull($gate->invoke($controller, $project(['validation' => ['blocking' => [], 'can_approve' => true]])));
    }

    public function test_the_render_endpoint_uses_the_same_critical_gate(): void
    {
        $source = file_get_contents((new \ReflectionClass(VideoGenerationController::class))->getFileName());
        $render = substr($source, strpos($source, 'public function render('), 2500);
        $this->assertStringContainsString('criticalBlock', $render);
    }
}
