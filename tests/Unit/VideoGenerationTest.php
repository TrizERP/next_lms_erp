<?php

namespace Tests\Unit;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Domain\AI\Support\ModelClient;
use App\Services\VideoGeneration\AiProviderCompleter;
use App\Services\VideoGeneration\ChapterBrief;
use App\Services\VideoGeneration\CinematicDirector;
use App\Services\VideoGeneration\FactVerifier;
use App\Services\VideoGeneration\Narration;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\PlanValidator;
use App\Services\VideoGeneration\SubtitleWriter;
use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\LocalVoice;
use App\Services\VideoGeneration\NarrationRevision;
use App\Services\VideoGeneration\NarrationSplitter;
use App\Services\VideoGeneration\VoiceException;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** No database, no network: the pure logic of the video pipeline, with a scripted model. */
class VideoGenerationTest extends TestCase
{
    private const TEXT = 'Plants make their own food using sunlight. This process is called photosynthesis and it happens in the leaves. '
        . 'Leaves contain a green pigment called chlorophyll which traps light energy. Water and carbon dioxide are the raw materials needed. '
        . 'Oxygen is released into the air as a by product of the process.';

    private function chapter(): array
    {
        return ['id' => 1, 'chapter_name' => 'How plants feed', 'standard_id' => 5, 'subject_id' => 2, 'sub_institute_id' => 1, 'standard_name' => '7', 'subject_name' => 'Science'];
    }

    private function source(): array
    {
        $names = [101 => 'Photosynthesis', 102 => 'Chlorophyll', 103 => 'Raw materials', 104 => 'Oxygen release'];
        $concepts = [];
        $intel = [];
        foreach ($names as $id => $name) {
            $concepts[] = ['id' => $id, 'name' => $name, 'description' => $name . ' description', 'definition' => $name . ' definition', 'topic_id' => 9];
            $intel[] = ['concept' => ['concept_name' => $name, 'difficulty' => 'Easy'], 'evidence' => [['source_text' => self::TEXT]], 'topic_name' => 'Food'];
        }

        return [
            'textbook' => [['md_content' => self::TEXT]],
            'topics' => [['id' => 9, 'name' => 'Food', 'description' => '']],
            'concepts' => $concepts,
            'semantic' => [['full_intelegance_json' => json_encode(['concepts' => $intel])]],
            'curricula' => [['id' => 7, 'sub_institute_id' => 1, 'standard_id' => 5, 'subject_id' => 2, 'status' => 'active', 'curriculum_name' => 'Test curriculum', 'extraction_id' => 0]],
            'curriculum_docs' => [],
            'outcomes' => [['id' => 1, 'curriculum_id' => 7, 'code' => 'LO1', 'description' => 'Explain photosynthesis']],
        ];
    }

    /** A narration of $words words made of distinct-ish text so two scenes do not look like copies. */
    private function narration(string $seed, int $words = 40): string
    {
        $out = [];
        for ($i = 0; $i < $words; $i++) {
            $out[] = $seed . 'w' . $i;
        }
        // Two sentences.
        $half = intdiv($words, 2);

        return ucfirst(implode(' ', array_slice($out, 0, $half))) . '. ' . ucfirst(implode(' ', array_slice($out, $half))) . '.';
    }

    private function scene(string $n, string $title, array $concepts, string $template, string $seed, array $params, bool $ref = true): array
    {
        return [
            'number' => (int) $n, 'title' => $title, 'concept_ids' => $concepts, 'outcome_codes' => $template === 'recap' ? [] : ['LO1'],
            'narration' => $this->narration($seed),
            'source_refs' => $ref ? [['quote' => 'Leaves contain a green pigment called chlorophyll which traps light energy.']] : [],
            'visual' => ['template' => $template, 'description' => 'Something the learner sees', 'animation_sequence' => [['at_sentence' => 1, 'action' => 'appears'], ['at_sentence' => 2, 'action' => 'moves']], 'params' => $params],
            'on_screen_text' => ['One', 'Two'],
            'voice_direction' => ['pace' => 'steady', 'tone' => 'warm', 'emphasis' => [], 'pauses' => []],
        ];
    }

    private ?Completer $lastCompleter = null;

    private function generator(array $script): PlanGenerator
    {
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn($this->source());

        return new PlanGenerator($this->lastCompleter = new class($script) implements Completer {
            public array $calls = [];

            public function __construct(private array $script)
            {
            }

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                foreach ($this->script as $needle => $reply) {
                    if (str_contains($prompt, $needle)) {
                        $this->calls[] = $needle;

                        return is_callable($reply) ? json_encode($reply($prompt)) : json_encode($reply);
                    }
                }
                throw new \RuntimeException('Unscripted prompt: ' . substr($prompt, 0, 80));
            }
        }, $loader);
    }

    // ---- plan generation -------------------------------------------------------------------------------------------------------

    public function test_invalid_json_is_retried_compactly_and_does_not_expose_the_model_reply(): void
    {
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn($this->source());
        $completer = new class implements Completer {
            public array $prompts = [];

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->prompts[] = $prompt;

                return '{"title":"Cell: The Building Block of Life","scenes":';
            }
        };
        $generator = new PlanGenerator($completer, $loader);

        try {
            $generator->generate($this->chapter(), [
                'durationMode' => 'auto',
                'videoType' => 'full_chapter',
                'narrationTone' => 'dynamic',
                'realLifeExamplesEnabled' => true,
                'visualStyle' => 'animated_visual_explanation',
            ]);
            $this->fail('Two incomplete JSON replies should fail clearly.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('malformed or incomplete JSON', $exception->getMessage());
            $this->assertStringContainsString('output capacity', $exception->getMessage());
            $this->assertStringNotContainsString('Cell: The Building Block of Life', $exception->getMessage());
        }

        $this->assertCount(2, $completer->prompts);
        $this->assertStringContainsString('one compact JSON object only', $completer->prompts[1]);
    }

    public function test_duplicate_and_missing_concepts_are_repaired_before_the_teacher_sees_the_plan(): void
    {
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $script = [
            // Outline: concept 101 is taught twice and concept 104 is forgotten.
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => ['LO1'], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Photosynthesis again', 'concept_ids' => [101, 103], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => fn (string $p) => ['scenes' => array_values(array_filter([
                str_contains($p, '"number":1,') ? $this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false) : null,
                str_contains($p, '"number":2,') ? $this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow) : null,
                str_contains($p, '"number":3,') ? $this->scene('3', 'Photosynthesis again', [101, 103], 'process_flow', 'alpha', $flow) : null,
                str_contains($p, '"number":4,') ? $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false) : null,
            ]))],
            // Fact check: nothing flagged.
            'against the SOURCE given with each scene' => ['scenes' => []],
            // Repair: drop the duplicate scene and add the missing concept in a new scene.
            'Fix this video plan' => ['scenes' => [], 'remove' => ['s3'], 'add' => [
                ['after' => 's2', 'scene' => $this->scene('0', 'Materials and oxygen', [103, 104], 'process_flow', 'beta', $flow) + ['id' => 'n1']],
            ]],
        ];
        $gen = $this->generator($script);
        $plan = $gen->generate($this->chapter(), ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation']);

        $r = $plan['validation']['report'];
        $this->assertSame(4, $r['concepts_covered']);
        $this->assertSame(0, $r['duplicate_concepts']);
        $this->assertSame(0, $r['errors'], json_encode($plan['validation']['issues']));
        $this->assertSame(['s1', 's2', 's3', 's4'], array_column($plan['scenes'], 'id'));
        $this->assertGreaterThan(0, $plan['validation']['rounds'][0]['errors']);
        $this->assertSame(0, end($plan['validation']['rounds'])['errors']);
        $this->assertSame('Test curriculum', $plan['curriculum']['name']);
        $this->assertSame(7, $plan['level']['grade']);
        // Sentences and legacy fields are derived for the renderer and the review screen.
        $this->assertCount(2, $plan['scenes'][1]['sentences']);
        $this->assertSame('process_flow', $plan['scenes'][1]['layout']);
    }

    public function test_revise_keeps_scenes_that_pass_and_asks_the_model_only_about_the_ones_that_fail(): void
    {
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $script = [
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => ['LO1'], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Inputs and oxygen', 'concept_ids' => [103, 104], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => fn (string $p) => ['scenes' => array_values(array_filter([
                str_contains($p, '"number":1,') ? $this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false) : null,
                str_contains($p, '"number":2,') ? $this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow) : null,
                str_contains($p, '"number":3,') ? $this->scene('3', 'Inputs and oxygen', [103, 104], 'process_flow', 'gamma', $flow) : null,
                str_contains($p, '"number":4,') ? $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false) : null,
            ]))],
            'against the SOURCE given with each scene' => ['scenes' => []],
            'Fix this video plan' => fn (string $p) => ['scenes' => [$this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow) + ['id' => 's2']]],
        ];
        $gen = $this->generator($script);
        $config = ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation'];
        $plan = $gen->generate($this->chapter(), $config);
        $this->assertSame(0, $plan['validation']['report']['errors'], json_encode($plan['validation']['issues']));
        $before = $this->lastCompleter->calls;

        // A plan that already passes is not rewritten: the model is asked nothing but the fact check.
        $again = $gen->revise($this->chapter(), $config, $plan);
        $this->assertSame(array_column($plan['scenes'], 'narration'), array_column($again['scenes'], 'narration'));
        $new = array_slice($this->lastCompleter->calls, count($before));
        $this->assertNotContains('Write ONLY these scenes', $new);
        $this->assertNotContains('Fix this video plan', $new);

        // A scene that now fails (its quote is gone and its picture is empty) is the only one sent back; the others are kept word for word.
        $broken = $plan;
        $broken['scenes'][1]['visual']['params'] = [];
        $fixed = $gen->revise($this->chapter(), $config, $broken);
        $this->assertContains('Fix this video plan', array_slice($this->lastCompleter->calls, count($before) + count($new)));
        foreach ([0, 2, 3] as $i) {
            $this->assertSame($plan['scenes'][$i]['narration'], $fixed['scenes'][$i]['narration'], 'scene ' . ($i + 1) . ' is untouched');
        }
        $this->assertNotSame([], $fixed['scenes'][1]['visual']['params']);
    }

    private function outcomeScript(array $repair): array
    {
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $noOutcome = fn (array $scene) => array_replace($scene, ['outcome_codes' => []]);

        return [
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => [], 'template' => 'process_flow'],
                ['title' => 'Inputs and oxygen', 'concept_ids' => [103, 104], 'outcome_codes' => [], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => fn (string $p) => ['scenes' => array_values(array_filter([
                str_contains($p, '"number":1,') ? $noOutcome($this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false)) : null,
                str_contains($p, '"number":2,') ? $noOutcome($this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow)) : null,
                str_contains($p, '"number":3,') ? $noOutcome($this->scene('3', 'Inputs and oxygen', [103, 104], 'process_flow', 'beta', $flow)) : null,
                str_contains($p, '"number":4,') ? $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false) : null,
            ]))],
            'against the SOURCE given with each scene' => ['scenes' => []],
            'Fix this video plan' => $repair,
        ];
    }

    private function outcomeConfig(): array
    {
        return ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation'];
    }

    public function test_a_learning_outcome_no_scene_covers_is_repaired_with_its_text_in_the_prompt(): void
    {
        $seen = '';
        $repair = function (string $p) use (&$seen) {
            $seen = $p;

            return ['scenes' => [$this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', ['steps' => ['Sunlight', 'Leaf', 'Food']]) + ['id' => 's2']]];
        };
        $plan = $this->generator($this->outcomeScript(['scenes' => []]) + [])->generate($this->chapter(), $this->outcomeConfig());
        // Without a working repair the outcome stays unresolved and blocks approval.
        $this->assertContains('missing_outcome', array_column($plan['validation']['blocking'], 'code'));
        $this->assertFalse($plan['validation']['can_approve']);

        $script = $this->outcomeScript([]);
        $script['Fix this video plan'] = $repair;
        $fixed = $this->generator($script)->generate($this->chapter(), $this->outcomeConfig());
        $this->assertStringContainsString('Learning outcomes no scene is mapped to yet', $seen);
        $this->assertStringContainsString('Explain photosynthesis', $seen);
        $this->assertSame([], $fixed['validation']['blocking']);
        $this->assertTrue($fixed['validation']['can_approve']);
        $this->assertContains('LO1', $fixed['scenes'][1]['outcome_codes']);
    }

    public function test_scenes_are_never_trimmed_to_fit_the_limit_and_the_overflow_is_reported(): void
    {
        config(['video_generation.max_scenes' => 4]);
        $script = $this->outcomeScript(['scenes' => []]);
        // A fifth, unrelated scene beyond the limit: it must stay in the outline, not be cut, and the plan must say so.
        $script['Group the concepts into scenes']['scenes'][] = ['title' => 'Extra', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [102]];
        $script['Write ONLY these scenes'] = fn (string $p) => ['scenes' => array_values(array_filter(array_map(
            fn ($n) => str_contains($p, '"number":' . $n . ',') ? $this->scene((string) $n, 'S' . $n, $n === 2 ? [101, 102] : ($n === 3 ? [103, 104] : []), $n === 1 ? 'concept_intro' : ($n >= 4 ? 'recap' : 'process_flow'), 'seed' . $n, $n === 1 ? ['question' => 'Q?'] : ($n >= 4 ? ['points' => ['a', 'b']] : ['steps' => ['a', 'b', 'c']]), false) : null,
            [1, 2, 3, 4, 5]
        )))];
        $plan = $this->generator($script)->generate($this->chapter(), $this->outcomeConfig());
        $this->assertCount(5, $plan['scenes']);
        $this->assertContains('too_many_scenes', array_column($plan['validation']['blocking'], 'code'));
        $this->assertFalse($plan['validation']['can_approve']);
    }

    public function test_a_retry_after_a_provider_failure_reuses_the_outline_and_scenes_already_written(): void
    {
        $failOnLastScene = true;
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $script = [
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => ['LO1'], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Materials', 'concept_ids' => [103, 104], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => function (string $p) use (&$failOnLastScene, $flow) {
                if ($failOnLastScene && str_contains($p, '"number":4,')) {
                    throw new \RuntimeException('The AI provider\'s quota is used up.');
                }

                return ['scenes' => array_values(array_filter([
                    str_contains($p, '"number":1,') ? $this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false) : null,
                    str_contains($p, '"number":2,') ? $this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow) : null,
                    str_contains($p, '"number":3,') ? $this->scene('3', 'Materials', [103, 104], 'process_flow', 'beta', $flow) : null,
                    str_contains($p, '"number":4,') ? $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false) : null,
                ]))];
            },
            'against the SOURCE given with each scene' => ['scenes' => []],
            'Fix this video plan' => ['scenes' => [], 'remove' => [], 'add' => []],
        ];
        $config = ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation'];
        $checkpoint = new \App\Services\VideoGeneration\PlanCheckpoint(sys_get_temp_dir() . '/plan-checkpoint-' . bin2hex(random_bytes(4)) . '.json');

        try {
            $this->generator($script)->generate($this->chapter(), $config, null, $checkpoint);
            $this->fail('The first run must stop at the provider failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('quota', $e->getMessage());
        }
        $this->assertSame(1, count(array_keys($this->lastCompleter->calls, 'Group the concepts into scenes', true)));

        $failOnLastScene = false;
        $plan = $this->generator($script)->generate($this->chapter(), $config, null, $checkpoint);
        $calls = array_count_values($this->lastCompleter->calls);

        $this->assertArrayNotHasKey('Group the concepts into scenes', $calls, 'the saved outline is reused');
        $this->assertSame(1, $calls['Write ONLY these scenes'], 'only the chunk that failed is written again');
        $this->assertSame(['s1', 's2', 's3', 's4'], array_column($plan['scenes'], 'id'));
        $checkpoint->clear();
    }
    public function test_a_scene_with_no_quote_gets_the_textbook_sentence_it_restates_without_a_model_call(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $scenes = [
            ['id' => 's1', 'narration' => 'Leaves contain a green pigment called chlorophyll which traps light energy for the plant to use.', 'source_refs' => []],
            ['id' => 's2', 'narration' => 'Imagine a busy kitchen where a chef is cooking a big feast for everyone at the village fair today.', 'source_refs' => []],
            ['id' => 's3', 'narration' => 'Leaves contain a green pigment called chlorophyll which traps light energy.', 'source_refs' => []],
        ];

        [$out, $grounded] = \App\Services\VideoGeneration\LocalGrounding::attach($scenes, ['s1', 's2'], $brief);

        $this->assertSame(['s1'], $grounded, 'only a scene that closely restates a textbook sentence is grounded');
        $this->assertSame('Leaves contain a green pigment called chlorophyll which traps light energy.', $out[0]['source_refs'][0]['quote']);
        $this->assertSame([], $out[1]['source_refs']);
        $this->assertSame([], $out[2]['source_refs'], 'scenes not named as ungrounded are untouched');
    }

    public function test_a_reply_cut_off_part_way_keeps_its_finished_items_but_plain_extraction_is_unchanged(): void
    {
        $reader = new class {
            use \App\Services\StudyDeck\ExtractsJson;

            public function plain(string $r): array
            {
                return $this->extractJson($r);
            }

            public function salvaged(string $r): array
            {
                return $this->extractJsonSalvaging($r);
            }
        };
        $cut = '{"scenes":[{"number":1,"title":"A"},{"number":2,"title":"B"},{"number":3,"title":"C and the ro';

        $this->assertSame([1, 2], array_column($reader->salvaged($cut)['scenes'], 'number'));
        $this->assertSame(['ok' => true], $reader->salvaged('```json{"ok":true}```'));
        $this->expectException(\RuntimeException::class);
        $reader->plain($cut);
    }

    public function test_only_the_scenes_a_cut_off_reply_missed_are_written_again(): void
    {
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $scene = fn (string $n) => match ($n) {
            '1' => $this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false),
            '2' => $this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow),
            '3' => $this->scene('3', 'Materials', [103, 104], 'process_flow', 'beta', $flow),
            default => $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false),
        };
        $script = [
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => ['LO1'], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Materials', 'concept_ids' => [103, 104], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => function (string $p) use ($scene) {
                $has = fn (string $n) => str_contains($p, '"number":' . $n . ',"role"');
                if ($has('1')) {
                    // The first group comes back without its third scene.
                    return ['scenes' => [$scene('1'), $scene('2')]];
                }

                return ['scenes' => array_values(array_filter([$has('3') ? $scene('3') : null, $has('4') ? $scene('4') : null]))];
            },
            'against the SOURCE given with each scene' => ['scenes' => []],
            'Fix this video plan' => ['scenes' => [], 'remove' => [], 'add' => []],
        ];
        $gen = $this->generator($script);
        $plan = $gen->generate($this->chapter(), ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation']);

        $this->assertSame(['s1', 's2', 's3', 's4'], array_column($plan['scenes'], 'id'));
        $this->assertSame(3, array_count_values($this->lastCompleter->calls)['Write ONLY these scenes'], 'group one, the missing scene, then the recap group');
    }
    public function test_a_retry_after_a_failed_repair_round_continues_from_the_repaired_scenes(): void
    {
        $flow = ['steps' => ['Sunlight', 'Leaf', 'Food']];
        $fixCalls = 0;
        $failSecondRound = true;
        $script = [
            'Group the concepts into scenes' => ['title' => 'Plants', 'summary' => 's', 'scenes' => [
                ['title' => 'Hook', 'concept_ids' => [], 'outcome_codes' => ['LO1'], 'template' => 'concept_intro'],
                ['title' => 'Photosynthesis', 'concept_ids' => [101, 102], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Photosynthesis again', 'concept_ids' => [101, 103], 'outcome_codes' => ['LO1'], 'template' => 'process_flow'],
                ['title' => 'Recap', 'concept_ids' => [], 'outcome_codes' => [], 'template' => 'recap', 'revisits' => [101]],
            ]],
            'Write ONLY these scenes' => fn (string $p) => ['scenes' => array_values(array_filter([
                str_contains($p, '"number":1,"role"') ? $this->scene('1', 'Hook', [], 'concept_intro', 'hook', ['question' => 'How do plants eat?'], false) : null,
                str_contains($p, '"number":2,"role"') ? $this->scene('2', 'Photosynthesis', [101, 102], 'process_flow', 'alpha', $flow) : null,
                str_contains($p, '"number":3,"role"') ? $this->scene('3', 'Photosynthesis again', [101, 103], 'process_flow', 'alpha', $flow) : null,
                str_contains($p, '"number":4,"role"') ? $this->scene('4', 'Recap', [], 'recap', 'omega', ['points' => ['a', 'b']], false) : null,
            ]))],
            'against the SOURCE given with each scene' => ['scenes' => []],
            'Fix this video plan' => function (string $p) use (&$fixCalls, &$failSecondRound, $flow) {
                $fixCalls++;
                if ($fixCalls === 1) {
                    // Round 1 changes a scene but leaves the duplicate, so a second round is needed.
                    return ['scenes' => [], 'remove' => [], 'add' => []];
                }
                if ($failSecondRound) {
                    throw new \RuntimeException('The AI provider\'s quota is used up.');
                }

                return ['scenes' => [], 'remove' => ['s3'], 'add' => [['after' => 's2', 'scene' => $this->scene('0', 'Materials and oxygen', [103, 104], 'process_flow', 'beta', $flow) + ['id' => 'n1']]]];
            },
        ];
        $config = ['durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic', 'realLifeExamplesEnabled' => true, 'visualStyle' => 'animated_visual_explanation'];
        $checkpoint = new \App\Services\VideoGeneration\PlanCheckpoint(sys_get_temp_dir() . '/plan-checkpoint-' . bin2hex(random_bytes(4)) . '.json');

        try {
            $this->generator($script)->generate($this->chapter(), $config, null, $checkpoint);
            $this->fail('Round 2 must fail on the provider error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('quota', $e->getMessage());
        }

        $failSecondRound = false;
        $plan = $this->generator($script)->generate($this->chapter(), $config, null, $checkpoint);
        $calls = array_count_values($this->lastCompleter->calls);

        $this->assertArrayNotHasKey('Group the concepts into scenes', $calls);
        $this->assertArrayNotHasKey('Write ONLY these scenes', $calls, 'the authored scenes are reused');
        $this->assertSame(1, $calls['Fix this video plan'], 'only round 2 is paid for again');
        $this->assertSame(4, $plan['validation']['report']['concepts_covered']);
        $checkpoint->clear();
    }
    public function test_scene_count_follows_the_chapter_not_a_fixed_duration(): void
    {
        $gen = $this->generator([]);
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $four = $gen->sceneRange($brief, ['durationMode' => 'auto', 'videoType' => 'full_chapter']);

        $many = $brief;
        $many['concepts'] = array_merge(...array_fill(0, 8, $brief['concepts']));
        $big = $gen->sceneRange($many, ['durationMode' => 'auto', 'videoType' => 'full_chapter']);

        $this->assertGreaterThan($four['target'], $big['target']);
        $this->assertGreaterThan($gen->sceneRange($many, ['durationMode' => 'concise', 'videoType' => 'full_chapter'])['target'], $gen->sceneRange($many, ['durationMode' => 'detailed', 'videoType' => 'full_chapter'])['target']);
    }

    public function test_cinematic_style_prompt_is_source_grounded_and_age_appropriate(): void
    {
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn($this->source());
        $completer = new class implements Completer {
            public string $system = '';
            public string $prompt = '';

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->system = $system;
                $this->prompt = $prompt;

                return '{"title":"Plants","summary":"A chapter video","scenes":[]}';
            }
        };
        $generator = new PlanGenerator($completer, $loader);

        try {
            $generator->generate($this->chapter(), [
                'durationMode' => 'auto',
                'videoType' => 'full_chapter',
                'narrationTone' => 'dynamic',
                'realLifeExamplesEnabled' => true,
                'visualStyle' => 'cinematic_video_explanation',
            ]);
            $this->fail('The incomplete scripted outline should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The model did not return a usable outline.', $exception->getMessage());
        }

        $this->assertStringContainsString('educational film, not a slide deck', $completer->system);
        $this->assertStringContainsString('Each scene must visibly explain its narration', $completer->system);
        // Nothing the renderer cannot draw is asked for: camera moves, lighting and environments are not requested, only ruled out.
        $this->assertStringContainsString('Do not ask for camera moves, lighting or environments', $completer->system);
        $this->assertStringNotContainsString('smooth camera moves', $completer->system);
        $this->assertStringNotContainsString('dynamic motivated lighting', $completer->system);
        $this->assertStringContainsString('only this selected chapter’s Curriculum, Textbook, Concept Intelligence evidence, and Learning Objectives', $completer->system);
        $this->assertStringContainsString('simple, age-appropriate, and natural when spoken', $completer->system);
        $this->assertStringContainsString('Cinematic scene design', $completer->prompt);
        $this->assertStringNotContainsString('camera', $completer->prompt);
    }

    public function test_experimental_3d_style_plans_as_grounded_cinematic_with_its_own_visual_direction(): void
    {
        $loader = $this->createMock(SourceLoader::class);
        $loader->method('load')->willReturn($this->source());
        $completer = new class implements Completer {
            public string $system = '';
            public string $prompt = '';

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->system = $system;
                $this->prompt = $prompt;

                return '{"title":"Plants","summary":"A chapter video","scenes":[]}';
            }
        };

        try {
            (new PlanGenerator($completer, $loader))->generate($this->chapter(), [
                'durationMode' => 'auto', 'videoType' => 'full_chapter', 'narrationTone' => 'dynamic',
                'realLifeExamplesEnabled' => true, 'visualStyle' => 'cinematic_3d_experimental',
            ]);
            $this->fail('The incomplete scripted outline should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('The model did not return a usable outline.', $exception->getMessage());
        }

        $this->assertStringContainsString('immersive 3D educational film', $completer->system);
        $this->assertStringContainsString('only this selected chapter’s Curriculum, Textbook, Concept Intelligence evidence, and Learning Objectives', $completer->system);
        $this->assertStringContainsString('Cinematic scene design', $completer->prompt);
    }

    public function test_the_experimental_3d_style_is_accepted_only_while_its_flag_is_on(): void
    {
        $controller = (new \ReflectionClass(\App\Http\Controllers\api\lms\VideoGenerationController::class))->newInstanceWithoutConstructor();
        $styles = new \ReflectionMethod($controller, 'visualStyles');
        $styles->setAccessible(true);

        config(['video_generation.cinematic_3d.enabled' => false]);
        $off = $styles->invoke($controller);
        $this->assertSame(['animated_visual_explanation', 'diagram_whiteboard', 'hybrid_2d_3d', 'cinematic_video_explanation'], $off);

        config(['video_generation.cinematic_3d.enabled' => true]);
        $on = $styles->invoke($controller);
        $this->assertSame([...$off, 'cinematic_3d_experimental'], $on);
    }

    // ---- validator ----------------------------------------------------------------------------------------------------------------

    public function test_validator_flags_ungrounded_wrong_visual_and_hard_reading(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $bad = $this->scene('1', 'X', [101], 'process_flow', 'gamma', ['steps' => ['only one']], false);
        $bad['narration'] = 'The plant grows 250 centimetres every day and this very long sentence keeps going on and on without any stop whatsoever to test the limit. Another.';
        $bad = (new PlanGenerator($this->createMock(\App\Services\StudyDeck\Contracts\Completer::class), $this->createMock(SourceLoader::class)))->normalize($bad, [], 's1');
        $bad['visual']['template'] = 'process_flow';
        $codes = array_column((new PlanValidator())->validate(['scenes' => [$bad]], $brief)['issues'], 'code');

        $this->assertContains('ungrounded_scene', $codes);
        $this->assertContains('bad_params', $codes);
        $this->assertContains('unsupported_number', $codes);
        $this->assertContains('missing_concept', $codes);
    }

    public function test_validator_rejects_unknown_templates_and_unscheduled_animation(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $s = $this->scene('1', 'X', [101], 'hologram', 'delta', []);
        $s['visual']['animation_sequence'] = [];
        $plan = (new PlanGenerator($this->createMock(\App\Services\StudyDeck\Contracts\Completer::class), $this->createMock(SourceLoader::class)))->normalize($s, [], 's1');
        $codes = array_column((new PlanValidator())->validate(['scenes' => [$plan]], $brief)['issues'], 'code');

        $this->assertContains('bad_template', $codes);
    }

    public function test_common_wrong_param_shapes_are_put_into_the_catalogue_shape(): void
    {
        $gen = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $make = fn (string $t, array $params) => $gen->normalize($this->scene('1', 'X', [101], $t, 'eps', $params), [], 's1');

        $cmp = $make('comparison', ['left' => 'Everyday: flexible meaning', 'right' => 'Scientific: precise meaning']);
        $eq = $make('equation_walkthrough', ['expression' => 'F = m a', 'terms' => [['F', 'Force'], ['m', 'Mass']]]);
        $tl = $make('timeline', ['events' => ['One' => 'first', 'Two' => 'second']]);
        foreach ([$cmp, $eq, $tl] as $scene) {
            $codes = array_column((new PlanValidator())->validate(['scenes' => [$scene]], $brief)['issues'], 'code');
            $this->assertNotContains('bad_params', $codes);
        }
        $this->assertSame('Everyday', $cmp['visual']['params']['left']['heading']);
        $this->assertSame('Force', $eq['visual']['params']['terms'][0]['note']);
    }

    public function test_outcome_code_with_suffix_counts_for_its_parent(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $scene = $this->scene('1', 'X', [101], 'process_flow', 'zeta', ['steps' => ['a', 'b']]);
        $scene['outcome_codes'] = ['LO1-LO-7'];
        $scene = (new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class)))->normalize($scene, [], 's1');
        $codes = array_column((new PlanValidator())->validate(['scenes' => [$scene]], $brief)['issues'], 'code');
        $this->assertNotContains('missing_outcome', $codes);
    }

    // ---- engine, gate, voice alignment, facts -------------------------------------------------------------------------------------

    public function test_catalogue_and_engine_registry_list_the_same_visuals(): void
    {
        $registryPath = rtrim((string) config('video_generation.engine.dir'), '/\\') . '/src/templates/registry.ts';
        $this->assertFileExists($registryPath, 'Set VIDEO_ENGINE_DIR to the lms_k12/video-engine package.');
        $registry = file_get_contents($registryPath);
        preg_match_all('/^\s{2}([a-z_]+):\s/m', (string) $registry, $m);
        $engine = $m[1];
        $catalogue = array_keys(config('video_visuals.templates'));
        sort($engine);
        sort($catalogue);

        $this->assertSame($catalogue, $engine, 'config/video_visuals.php and VIDEO_ENGINE_DIR/src/templates/registry.ts must list the same templates');
        foreach (config('video_visuals.templates') as $name => $t) {
            $this->assertTrue($t['engine_ready'], "{$name} is in the catalogue but not marked ready");
        }
    }

    public function test_a_visual_the_engine_cannot_draw_blocks_rendering_instead_of_being_downgraded(): void
    {
        config(['video_visuals.templates.hologram' => ['use' => 'x', 'params' => ['a' => 'string'], 'engine_ready' => false]]);
        $gen = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $scene = $gen->normalize($this->scene('1', 'X', [101], 'hologram', 'eta', ['a' => 'b']), [], 's1');
        $gate = (new PlanValidator())->visuals([$scene]);

        $this->assertSame(['hologram' => 1], $gate['unsupported']);
        $this->assertContains('unsupported_visual', array_column($gate['issues'], 'code'));
        $this->assertSame('error', array_values(array_filter($gate['issues'], fn ($i) => $i['code'] === 'unsupported_visual'))[0]['severity']);
    }

    public function test_a_supported_verdict_without_a_real_textbook_quote_is_not_believed(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $plan = ['scenes' => [['id' => 's1', 'narration' => 'Plants make food using sunlight.', 'concept_ids' => [101], 'visual' => ['params' => []]]]];
        $reply = ['scenes' => [['id' => 's1', 'claims' => [
            ['claim' => 'Plants use sunlight', 'verdict' => 'supported', 'source' => 'Plants make their own food using sunlight.'],
            ['claim' => 'Plants drink 10 litres a day', 'verdict' => 'supported', 'source' => 'Plants drink ten litres of water every single day.'],
            ['claim' => 'Plants are like kitchens', 'verdict' => 'extension', 'source' => null],
            ['claim' => 'Plants never need water', 'verdict' => 'unsupported', 'source' => null, 'note' => 'contradicts the text'],
        ]]]];
        $completer = new class($reply) implements Completer {
            public function __construct(private array $reply)
            {
            }

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                return json_encode($this->reply);
            }
        };
        $v = (new FactVerifier($completer))->verify($plan, $brief);

        $verdicts = array_column($v['scenes']['s1']['claims'], 'verdict');
        $this->assertSame(['supported', 'unverified', 'extension', 'unsupported'], $verdicts);
        $this->assertSame(1, $v['summary']['unsupported']);
        $this->assertCount(1, (new FactVerifier($completer))->issues($v));
        $this->assertNotEmpty($v['limitations']);
    }

    public function test_a_second_fact_check_only_sends_scenes_that_changed(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $scene = fn (string $id, string $text) => ['id' => $id, 'narration' => $text, 'concept_ids' => [101], 'visual' => ['params' => []]];
        $completer = new class implements Completer {
            public array $asked = [];

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                // The scene items start with the id; the prompt's own JSON example also names "s1", so match the item shape only.
                preg_match_all('/\{"id":"(s\d+)","narration"/', $prompt, $m);
                $this->asked[] = array_values(array_unique($m[1]));

                return json_encode(['scenes' => array_map(fn ($id) => ['id' => $id, 'claims' => [['claim' => 'x', 'verdict' => 'extension', 'source' => null]]], array_values(array_unique($m[1])))]);
            }
        };
        $verifier = new FactVerifier($completer);
        $first = $verifier->verify(['scenes' => [$scene('s1', 'Plants make food.'), $scene('s2', 'Leaves are green.')]], $brief);
        $second = $verifier->verify(['scenes' => [$scene('s1', 'Plants make food.'), $scene('s2', 'Leaves trap light.')]], $brief);

        $this->assertSame([['s1', 's2'], ['s2']], $completer->asked);
        $this->assertSame(0, $second['summary']['scenes_unchecked']);
        $this->assertCount(1, $second['scenes']['s1']['claims']);
        $this->assertSame($first['scenes']['s1']['claims'], $second['scenes']['s1']['claims']);
    }

    public function test_retired_gemini_ids_map_to_models_that_exist(): void
    {
        $map = (array) config('ai.retired_gemini_models');
        $this->assertSame('gemini-3.1-pro-preview', $map['gemini-2.5-pro']);
        $this->assertSame('gemini-3.6-flash', $map['gemini-2.5-flash']);
        $this->assertNotContains('gemini-3.6-pro', $map, 'gemini-3.6-pro is not served by the Gemini API');
        $this->assertArrayNotHasKey('gemini-3.6-flash', $map, 'a live model must pass through unchanged');
    }

    // ---- central AI Provider integration -----------------------------------------------------------------------------------------

    public function test_video_plan_completer_uses_the_central_module_client_and_requests_json(): void
    {
        $client = $this->createMock(ModelClient::class);
        $client->expects($this->once())
            ->method('chat')
            ->with(
                [
                    ['role' => 'system', 'content' => 'system words'],
                    ['role' => 'user', 'content' => 'user words'],
                ],
                null,
                1234,
                0.2,
                true,
                300,
            )
            ->willReturn('{"ok":true}');

        $text = (new AiProviderCompleter($client, 300))->complete('system words', 'user words', 1234);

        $this->assertSame('{"ok":true}', $text);
    }

    // ---- standards ----------------------------------------------------------------------------------------------------------------

    public function test_reading_level_follows_the_standard(): void
    {
        $b = new ChapterBrief();
        $this->assertSame(1, $b->grade('Grade 1'));
        $this->assertSame(9, $b->grade('Std 9 - A'));
        $this->assertSame(9, $b->grade('no number'));
        $this->assertGreaterThan($b->level(8)['avg_sentence_words'], $b->level(9)['avg_sentence_words']);
        $this->assertGreaterThan($b->level(9)['avg_sentence_words'], $b->level(12)['avg_sentence_words']);
        $this->assertGreaterThan($b->level(1)['avg_sentence_words'], $b->level(4)['avg_sentence_words']);
    }

    // ---- narration, subtitles, wav ------------------------------------------------------------------------------------------------

    public function test_narration_is_split_into_sentences_and_cleaned(): void
    {
        $this->assertSame('Plants make food by photosynthesis.', Narration::clean("**Plants**  make food\nby `photosynthesis`."));
        $this->assertSame(['One thing.', 'Another one!', 'And a question?'], Narration::sentences('One thing. Another one! And a question?'));
    }

    public function test_subtitles_follow_the_real_sentence_timings(): void
    {
        $w = new SubtitleWriter();
        $cues = $w->cuesFromTimings([
            ['text' => 'First sentence here.', 'start' => 10.0, 'end' => 12.5],
            ['text' => 'Second one.', 'start' => 13.0, 'end' => 14.0],
        ]);

        $this->assertCount(2, $cues);
        $this->assertEqualsWithDelta(10.0, $cues[0]['start'], 0.001);
        $this->assertEqualsWithDelta(13.0, $cues[1]['start'], 0.001);
        $this->assertEqualsWithDelta(14.0, $cues[1]['end'], 0.001);
        $this->assertStringContainsString("WEBVTT\n\n1\n00:00:10.000 --> 00:00:12.500", $w->vtt($cues));
        $this->assertStringContainsString('00:00:13,000 --> 00:00:14,000', $w->srt($cues));
    }

    public function test_long_sentences_are_split_into_short_cues(): void
    {
        $long = str_repeat('a moderately long phrase of words, ', 8) . 'end.';
        foreach ((new SubtitleWriter())->split($long) as $part) {
            $this->assertLessThanOrEqual(90, mb_strlen($part));
        }
    }

    // ---- local voice -------------------------------------------------------------------------------------------------------------

    public function test_both_voices_are_available_and_female_is_the_default(): void
    {
        $voices = config('video_generation.voice.voices');
        $this->assertSame(['en-IN-female', 'en-IN-male'], array_keys($voices));
        $this->assertSame('female', $voices['en-IN-female']['engine']);
        $this->assertSame('male', $voices['en-IN-male']['engine']);
        $this->assertNull(config('video_generation.speech'), 'no Gemini speech configuration is left in the video pipeline');
    }

    public function test_long_compound_questions_are_split_into_short_ones_and_nothing_else_changes(): void
    {
        $this->assertSame(
            'Have you ever wondered how scientists actually know that a new medicine works? Or how a star forms?',
            NarrationSplitter::splitOne('Have you ever wondered how scientists actually know that a new medicine works or how a star forms?')
        );
        $this->assertNull(NarrationSplitter::splitOne('What if our prediction is wrong?'));
        $this->assertNull(NarrationSplitter::splitOne('Plants make food using sunlight and they release oxygen into the air around them every single day of the year.'));
        $r = NarrationSplitter::questions('Intro sentence here. Why do some objects float, and why do others sink when we place them in the same container of water? Done.');
        $this->assertSame('Intro sentence here. Why do some objects float? And why do others sink when we place them in the same container of water? Done.', $r['text']);
        $this->assertCount(1, $r['changes']);
    }

    public function test_the_plan_writer_applies_the_question_split_so_the_teacher_approves_it(): void
    {
        $gen = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $scene = $this->scene('1', 'Hook', [], 'concept_intro', 'q', ['question' => 'x'], false);
        $scene['narration'] = 'Have you ever wondered how scientists actually know that a new medicine works or how a star forms? Let us find out together today.';
        $n = $gen->normalize($scene, [], 's1');

        $this->assertStringContainsString('works? Or how a star forms?', $n['narration']);
        $this->assertCount(3, $n['sentences']);
    }

    public function test_a_long_question_is_flagged_for_the_teacher(): void
    {
        $brief = (new ChapterBrief())->build($this->chapter(), $this->source());
        $gen = new PlanGenerator($this->createMock(Completer::class), $this->createMock(SourceLoader::class));
        $scene = $this->scene('1', 'X', [101], 'process_flow', 'theta', ['steps' => ['a', 'b']]);
        $scene['narration'] = 'Photosynthesis is how plants make food from light. What would happen to every living thing on this planet if the plants in every forest and every field were to stop making their own food for a whole year?';
        $plan = $gen->normalize($scene, [], 's1');

        $this->assertContains('long_question', array_column((new PlanValidator())->validate(['scenes' => [$plan]], $brief)['issues'], 'code'));
    }

    public function test_edited_narration_is_tracked_against_the_approved_text(): void
    {
        $before = [['id' => 's1', 'narration' => 'The approved words of scene one.'], ['id' => 's2', 'narration' => 'Scene two stays the same.']];
        $edited = [['id' => 's1', 'narration' => 'Different words for scene one now.'], ['id' => 's2', 'narration' => 'Scene two  stays the same.']];

        $rev = NarrationRevision::track($before, $edited, []);
        $this->assertSame(['s1'], array_keys($rev));
        $this->assertSame('The approved words of scene one.', $rev['s1']['from']);

        // A second edit keeps the ORIGINAL approved text, and changing it back clears the flag.
        $again = [['id' => 's1', 'narration' => 'Yet another version of scene one.'], ['id' => 's2', 'narration' => 'Scene two stays the same.']];
        $rev2 = NarrationRevision::track($edited, $again, $rev);
        $this->assertSame('The approved words of scene one.', $rev2['s1']['from']);
        $back = [['id' => 's1', 'narration' => 'The approved words of scene one.'], ['id' => 's2', 'narration' => 'Scene two stays the same.']];
        $this->assertSame([], NarrationRevision::track($again, $back, $rev2));
    }

    /** A LocalVoice whose Node and Python runs are replaced, so the cache logic is tested without synthesising anything. */
    private function voiceWithStub(array &$log): LocalVoice
    {
        config(['video_generation.work_dir' => 'video-generation-test-' . uniqid(), 'video_generation.voice.python' => PHP_BINARY]);
        $runner = function (array $cmd, string $cwd, array $env, int $timeout) use (&$log) {
            if (str_ends_with($cmd[1] ?? '', 'analyze.mjs')) {
                $in = json_decode(file_get_contents($cmd[2]), true);
                $sentences = [];
                foreach ($in['scenes'] as $sc) {
                    foreach (Narration::sentences($sc['narration']) as $k => $t) {
                        $sentences[] = ['id' => $sc['id'] . '.' . ($k + 1), 'sceneId' => $sc['id'], 'text' => $t, 'intent' => 'explain', 'rate' => 1.0];
                    }
                }
                file_put_contents($cmd[3], json_encode(['sentences' => $sentences]));
                $log[] = 'analyze';

                return ['code' => 0, 'out' => '', 'err' => ''];
            }
            // render.py <plan> <out_dir> --voice V --base-speed S --scenes a,b ...
            $outDir = $cmd[4];
            $voice = $cmd[array_search('--voice', $cmd) + 1];
            $ids = explode(',', $cmd[array_search('--scenes', $cmd) + 1]);
            $plan = json_decode(file_get_contents($cmd[3]), true)['sentences'];
            @mkdir($outDir, 0777, true);
            $scenes = [];
            foreach ($ids as $id) {
                // a small but whole WAV (the cache re-speaks files that are not); the voice name is the PCM payload, so voices still differ
                $pcm = str_pad($voice, 64, "\0");
                file_put_contents("$outDir/$id.wav", 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm);
                $t = 0.2;
                $sents = [];
                foreach (array_filter($plan, fn ($s) => $s['sceneId'] === $id) as $s) {
                    $sents[] = ['id' => $s['id'], 'text' => $s['text'], 'start' => $t, 'end' => $t + 2.0, 'intent' => 'explain', 'words' => []];
                    $t += 2.5;
                }
                $scenes[] = ['id' => $id, 'file' => "$id.wav", 'seconds' => $t + 0.7, 'sentences' => $sents];
            }
            file_put_contents("$outDir/manifest.json", json_encode(['scenes' => $scenes]));
            $log[] = 'render:' . $voice . ':' . implode(',', $ids);

            return ['code' => 0, 'out' => '', 'err' => ''];
        };

        return new LocalVoice(new EngineReadiness(), $runner);
    }

    public function test_voice_is_cached_per_scene_and_only_changed_or_new_voice_scenes_are_spoken_again(): void
    {
        $log = [];
        $voice = $this->voiceWithStub($log);
        $scenes = [
            ['id' => 's1', 'title' => 'One', 'narration' => 'First scene has two sentences. Here is the second one.', 'visual' => ['template' => 'process_flow']],
            ['id' => 's2', 'title' => 'Two', 'narration' => 'Second scene is a single sentence only.', 'visual' => ['template' => 'recap']],
        ];
        $rel = config('video_generation.work_dir') . '/p1';

        $first = $voice->synthesize($scenes, [], 'en-IN-female', $rel);
        $this->assertSame(['analyze', 'render:female:s1,s2'], $log);
        $this->assertFalse($first['s1']['cached']);
        $this->assertCount(2, $first['s1']['timings']);

        $log = [];
        $again = $voice->synthesize($scenes, [], 'en-IN-female', $rel);
        $this->assertSame(['analyze'], $log, 'nothing is spoken again when nothing changed');
        $this->assertTrue($again['s1']['cached'] && $again['s2']['cached']);

        // One scene's narration is edited: only that scene is spoken again.
        $log = [];
        $scenes[1]['narration'] = 'Second scene now says something else entirely.';
        $edited = $voice->synthesize($scenes, [], 'en-IN-female', $rel);
        $this->assertSame(['analyze', 'render:female:s2'], $log);
        $this->assertTrue($edited['s1']['cached']);
        $this->assertFalse($edited['s2']['cached']);

        // The other voice has its own cache; the first voice's stays valid.
        $log = [];
        $voice->synthesize($scenes, [], 'en-IN-male', $rel);
        $this->assertSame(['analyze', 'render:male:s1,s2'], $log);
        $log = [];
        $this->assertTrue($voice->synthesize($scenes, [], 'en-IN-female', $rel)['s1']['cached']);

        // A sample or a revised scene: only the asked scene is considered, the analysis still sees the whole chapter.
        $log = [];
        $scenes[0]['narration'] = 'First scene was revised after approval today.';
        $one = $voice->synthesize($scenes, [], 'en-IN-female', $rel, null, ['s1']);
        $this->assertSame(['analyze', 'render:female:s1'], $log);
        $this->assertSame(['s1'], array_keys($one));

        Storage::disk('local')->deleteDirectory(config('video_generation.work_dir'));
    }

    public function test_a_failing_voice_run_is_a_voice_failure_not_a_render_failure(): void
    {
        config(['video_generation.work_dir' => 'video-generation-test-' . uniqid(), 'video_generation.voice.python' => PHP_BINARY]);
        $voice = new LocalVoice(new EngineReadiness(), fn () => ['code' => 1, 'out' => '', 'err' => 'model file missing']);
        $scenes = [['id' => 's1', 'title' => 'One', 'narration' => 'Only one sentence is here.', 'visual' => ['template' => 'recap']]];

        try {
            $voice->synthesize($scenes, [], 'en-IN-female', config('video_generation.work_dir') . '/p');
            $this->fail('Expected a voice failure.');
        } catch (VoiceException $e) {
            $this->assertInstanceOf(\RuntimeException::class, $e);
            $this->assertStringContainsString('could not be analysed', $e->getMessage());
        }
        Storage::disk('local')->deleteDirectory(config('video_generation.work_dir'));
    }

    public function test_voice_readiness_reports_every_missing_part(): void
    {
        $engineDir = config('video_generation.voice.dir');
        config(['video_generation.voice.python' => '', 'video_generation.voice.dir' => sys_get_temp_dir() . '/no-voice-engine-' . uniqid()]);
        $none = new LocalVoice(new EngineReadiness(), fn () => ['code' => 1, 'out' => '', 'err' => '']);
        $r = $none->check();
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not deployed', $r['problems'][0]);

        config(['video_generation.voice.python' => PHP_BINARY, 'video_generation.voice.dir' => $engineDir]);
        $missingParts = new LocalVoice(new EngineReadiness(), fn () => ['code' => 1, 'out' => json_encode(['ok' => false, 'problems' => ["Python package 'numpy' is not installed (ModuleNotFoundError).", 'Voice model weights are missing in x: config.json.']]), 'err' => '']);
        $r = $missingParts->check();
        $this->assertFalse($r['ok']);
        $this->assertCount(2, $r['problems']);

        $good = new LocalVoice(new EngineReadiness(), fn () => ['code' => 0, 'out' => json_encode(['ok' => true, 'problems' => [], 'voices' => ['female', 'male']]), 'err' => '']);
        $this->assertTrue($good->check()['ok']);
    }

    public function test_long_sentence_cues_follow_the_real_word_times(): void
    {
        $text = 'In this stage we will discover that science is an account of the methods used to find truth and to test every idea carefully.';
        $tokens = explode(' ', $text);
        $words = [];
        foreach ($tokens as $i => $w) {
            // Words are not evenly spaced: the 12th word starts after a long pause.
            $start = 10.0 + $i * 0.3 + ($i >= 12 ? 1.0 : 0.0);
            $words[] = ['word' => $w, 'start' => $start, 'end' => $start + 0.25];
        }
        $cues = (new SubtitleWriter())->cuesFromTimings([['text' => $text, 'start' => 10.0, 'end' => $words[count($words) - 1]['end'], 'words' => $words]]);

        $this->assertGreaterThan(1, count($cues));
        $this->assertSame($text, implode(' ', array_column($cues, 'text')));
        $this->assertEqualsWithDelta($words[0]['start'], $cues[0]['start'], 0.001);
        // The second cue starts exactly on its own first word (not at a share of the sentence's time).
        $firstOfSecond = count(explode(' ', $cues[0]['text']));
        $this->assertEqualsWithDelta($words[$firstOfSecond]['start'], $cues[1]['start'], 0.001);
        $this->assertEqualsWithDelta($words[count($words) - 1]['end'], $cues[count($cues) - 1]['end'], 0.001);
        // No gap between the pieces of one sentence.
        $this->assertEqualsWithDelta($cues[1]['start'], $cues[0]['end'], 0.001);
    }

    // ---- Cinematic 3D director stage (scripted model; the real engine compiler runs; no database, no network) -----------------------------

    private function directorScenes(): array
    {
        $sentences = ['First we mix the colours in a bowl.', 'Then we stir slowly for a minute.', 'Next we wait for it to settle.', 'Finally we note the result.'];

        return [[
            'id' => 's1', 'title' => 'Making a mixture', 'narration' => implode(' ', $sentences), 'sentences' => $sentences, 'concept_ids' => [101],
            'visual' => ['template' => 'process_flow', 'params' => ['steps' => ['Mix the colours', 'Stir slowly', 'Wait to settle', 'Note the result']]],
        ]];
    }

    private function directorBrief(): array
    {
        return ['standard' => 'Class 7', 'concepts' => [['id' => 101, 'name' => 'Mixture', 'definition' => 'A mixture is made by mixing substances.', 'evidence' => [], 'examples' => []]]];
    }

    /** @param list<string|\Throwable> $replies */
    private function scriptedCompleter(array $replies): Completer
    {
        return new class($replies) implements Completer {
            public array $stages = [];

            public function __construct(private array $replies)
            {
            }

            public function stage(string $s): void
            {
                $this->stages[] = $s;
            }

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $r = array_shift($this->replies) ?? throw new \RuntimeException('no more scripted replies');
                if ($r instanceof \Throwable) {
                    throw $r;
                }

                return $r;
            }
        };
    }

    private function directorWorkDir(): string
    {
        $d = sys_get_temp_dir() . '/c3d-test-' . bin2hex(random_bytes(4));
        mkdir($d);

        return $d;
    }

    private function skipWithoutEngine(): void
    {
        if (!is_file(config('video_generation.engine.dir') . '/scripts/direct.mjs')) {
            $this->markTestSkipped('The video engine is not deployed on this machine.');
        }
    }

    public function test_director_accepts_only_engine_names_repairs_once_and_drops_misleading_pictures(): void
    {
        $this->skipWithoutEngine();
        $completer = $this->scriptedCompleter([
            // "tre" is a near miss of "tree" (snapped); "flying_saucer" is not a prop, so one repair call is made for this scene
            '{"scenes":[{"id":"s1","env":"lab","props":[{"u":2,"prop":"tre"},{"u":1,"prop":"flying_saucer"}],"why":"apparatus"}]}',
            '{"scenes":[{"id":"s1","props":[{"u":1,"prop":"flask:liquid"},{"u":2,"prop":"clock"}],"why":"mixing in a flask"}]}',
            '{"items":[{"k":1,"verdict":"faithful","note":""},{"k":2,"verdict":"misleading","note":"stirring is not time"}]}',
        ]);
        $work = $this->directorWorkDir();
        $out = (new CinematicDirector())->direct($this->directorScenes(), $this->directorBrief(), $work, $completer);

        $this->assertSame(['direct', 'direct_repair', 'fact_check'], $completer->stages);
        $this->assertSame([1, 1, 1], [$out['report']['calls'], $out['report']['repair_calls'], $out['report']['check_calls']]);
        $this->assertSame(['flask:liquid'], array_values($out['hints']['s1']['props']), 'only the faithful picture survives');
        $this->assertSame(1, $out['report']['picture_check']['misleading']);
        $this->assertStringContainsString('flying_saucer', implode(' ', $out['report']['issues']));
        $this->assertLessThan($out['report']['units']['plain_shapes_before'], $out['report']['units']['plain_shapes_after']);

        // An unchanged plan re-uses the stored answer: a completer that would fail is never called.
        $again = (new CinematicDirector())->direct($this->directorScenes(), $this->directorBrief(), $work, $this->scriptedCompleter([]));
        $this->assertTrue($again['report']['cached']);
        $this->assertSame($out['hints'], $again['hints']);
    }

    public function test_director_uses_no_choice_when_the_picture_check_cannot_run(): void
    {
        $this->skipWithoutEngine();
        $completer = $this->scriptedCompleter([
            '{"scenes":[{"id":"s1","props":[{"u":1,"prop":"flask:liquid"}],"why":"x"}]}',
            new \RuntimeException('quota'),
        ]);
        $out = (new CinematicDirector())->direct($this->directorScenes(), $this->directorBrief(), $this->directorWorkDir(), $completer);

        $this->assertSame([], $out['hints']);
        $this->assertSame('*', $out['report']['dropped'][0]['scene']);
        $this->assertSame($out['report']['units']['plain_shapes_before'], $out['report']['units']['plain_shapes_after']);
    }

    public function test_director_failure_never_blocks_the_render(): void
    {
        $this->skipWithoutEngine();
        $out = (new CinematicDirector())->direct($this->directorScenes(), $this->directorBrief(), $this->directorWorkDir(), $this->scriptedCompleter(['not json at all']));

        $this->assertSame([], $out['hints']);
        $this->assertNotEmpty($out['report']['issues']);
    }
}
