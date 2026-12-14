<?php

namespace Tests\Unit;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\PlanValidator;
use App\Services\VideoGeneration\VisualEngineV2;
use ReflectionProperty;
use Tests\Support\VideoEngineTestCase;

/**
 * Visual engine v2, backend side: when it is active, how its scenes are validated, bound to the spoken words and shaped into a plan.
 * No database and no network. The engine calls are faked, except two tests that run the real planner CLI and skip when it is not deployed.
 */
class VideoVisualEngineV2Test extends VideoEngineTestCase
{
    private const ENGINE = 'd:/Vivek Work/next/lms_k12/video-engine';

    protected function setUp(): void
    {
        parent::setUp();
        // The engine is a sibling checkout of this backend unless VIDEO_ENGINE_DIR says otherwise; never a path from one developer's machine.
        $engine = getenv('VIDEO_ENGINE_DIR') ?: (is_dir(self::ENGINE) ? self::ENGINE : dirname(base_path()) . '/lms_k12/video-engine');
        config(['video_generation.engine.dir' => $engine, 'video_generation.features.visual_engine_v2' => true]);
    }

    private function scene(array $extra = []): array
    {
        return $extra + [
            'id' => 's2', 'title' => 'Adding fractions', 'role' => 'teach', 'narration' => 'Add three over four and one over six. Make the bottoms equal first. Now add the tops.',
            'concept_ids' => [7], 'source_refs' => [],
            'visual' => ['template' => 'scene_v2', 'description' => 'The sum builds up', 'animation_sequence' => [['at_sentence' => 1, 'action' => 'Show']], 'params' => ['version' => 2, 'layout' => ['preset' => 'full'], 'panels' => []]],
        ];
    }

    /** A runner standing in for node: answers each planner command with the given payloads. */
    private function runner(array &$calls, array $answers): \Closure
    {
        return function (array $cmd, string $cwd, array $env, int $timeout) use (&$calls, $answers): array {
            $request = json_decode((string) file_get_contents($cmd[3]), true);
            $calls[] = [$cmd[2], $request];
            file_put_contents($cmd[4], json_encode($answers[$cmd[2]] ?? []));

            return ['code' => 0, 'out' => '', 'err' => ''];
        };
    }

    public function test_v2_is_active_only_with_the_flag_and_a_v2_style(): void
    {
        $this->assertTrue(VisualEngineV2::active(['visualStyle' => 'hybrid_2d_3d']));
        $this->assertSame(['whiteboard', '2d', '3d'], VisualEngineV2::modes(['visualStyle' => 'hybrid_2d_3d']));
        $this->assertSame(['whiteboard', '2d'], VisualEngineV2::modes(['visualStyle' => 'diagram_whiteboard']));
        $this->assertFalse(VisualEngineV2::active(['visualStyle' => 'animated_visual_explanation']), 'the legacy styles never use v2');
        $this->assertNull(VisualEngineV2::modes(['visualStyle' => 'cinematic_video_explanation']));
        config(['video_generation.features.visual_engine_v2' => false]);
        $this->assertFalse(VisualEngineV2::active(['visualStyle' => 'hybrid_2d_3d']), 'flag off');
    }

    public function test_roles_choose_the_voice_template_and_the_practice_pause(): void
    {
        $this->assertSame('concept_intro', VisualEngineV2::voiceTemplate($this->scene(['role' => 'hook'])));
        $this->assertSame('knowledge_check', VisualEngineV2::voiceTemplate($this->scene(['role' => 'practice'])));
        $this->assertSame('recap', VisualEngineV2::voiceTemplate($this->scene(['role' => 'recap'])));
        $this->assertSame('scene_v2', VisualEngineV2::voiceTemplate($this->scene(['role' => 'teach'])));
        $legacy = ['visual' => ['template' => 'comparison']];
        $this->assertSame('comparison', VisualEngineV2::voiceTemplate($legacy), 'a legacy scene keeps its own template');
        $this->assertSame([], VisualEngineV2::voiceLimits($legacy));
        $this->assertSame([], VisualEngineV2::voiceLimits($this->scene()));
        $this->assertSame(['maxPauseMs' => 9000], VisualEngineV2::voiceLimits($this->scene(['role' => 'practice'])));
        $this->assertTrue(VisualEngineV2::isRevisiting($this->scene(['role' => 'worked_example'])));
        $this->assertFalse(VisualEngineV2::isRevisiting($this->scene()));
    }

    public function test_animation_beats_come_from_when_panels_enter(): void
    {
        $scene = ['version' => 2, 'panels' => [
            ['id' => 'a', 'component' => 'maths.number_line', 'params' => []],
            ['id' => 'b', 'component' => 'maths.fraction_model', 'params' => [], 'enter' => ['sentence' => 1, 'say' => 'bottoms']],
            ['id' => 'c', 'component' => 'board.keypoints', 'params' => [], 'enter' => ['after' => 'b']],
            ['id' => 'd', 'component' => 'three.solid', 'params' => [], 'enter' => ['sentence' => 99]],
        ], 'camera' => [['at' => ['sentence' => 2], 'focus' => 'b']]];
        $beats = PlanGenerator::v2Beats($scene, 3);
        $this->assertSame([1, 2, 3, 3], array_column($beats, 'at_sentence'), 'sentences count from 1 here, clamped to the scene');
        $this->assertSame('Show the number line', $beats[0]['action']);
        $this->assertSame([['at_sentence' => 1, 'action' => 'Show the scene']], PlanGenerator::v2Beats(['panels' => [['id' => 'x', 'component' => 'a.b', 'enter' => ['ms' => 10]]]], 2));
    }

    public function test_the_validator_refuses_a_v2_scene_in_a_project_that_does_not_use_v2(): void
    {
        $gate = (new PlanValidator())->visuals([$this->scene()], null);
        $this->assertSame('bad_template', $gate['issues'][0]['code']);
    }

    public function test_the_validator_reports_what_the_engine_checker_finds(): void
    {
        $calls = [];
        $answers = ['check' => ['results' => [['id' => 's2', 'issues' => [
            ['path' => 'panels[0].params.result', 'message' => '3/4 + 1/6 is 11/12, not 5/6', 'level' => 'error'],
            ['path' => 'panels[1]', 'message' => 'no enter', 'level' => 'warning'],
        ]]]]];
        $v2 = new VisualEngineV2(new \App\Services\VideoGeneration\EngineReadiness(), $this->runner($calls, $answers));
        $gate = (new PlanValidator(v2: $v2))->visuals([$this->scene()], ['whiteboard', '2d']);
        $this->assertSame(['v2_visual', 'v2_visual_hint'], array_column($gate['issues'], 'code'));
        $this->assertSame(['error', 'warning'], array_column($gate['issues'], 'severity'));
        $this->assertSame(['whiteboard', '2d'], $calls[0][1]['modes']);
        $this->assertSame(['Add three over four and one over six.', 'Make the bottoms equal first.', 'Now add the tops.'], $calls[0][1]['items'][0]['sentences']);
    }

    public function test_a_checker_that_cannot_run_blocks_instead_of_passing(): void
    {
        $v2 = new VisualEngineV2(new \App\Services\VideoGeneration\EngineReadiness(), fn () => ['code' => 1, 'out' => '', 'err' => 'node missing']);
        $issues = $v2->check([$this->scene()], ['whiteboard']);
        $this->assertSame('v2_unchecked', $issues[0]['code']);
        $this->assertSame('error', $issues[0]['severity']);
    }

    public function test_revisiting_roles_may_repeat_a_concept_without_a_duplicate_error(): void
    {
        $brief = ['concepts' => [['id' => 7, 'name' => 'Adding', 'topic' => 'T', 'definition' => '', 'difficulty' => 'easy', 'evidence' => []]], 'textbook' => '', 'evidence_text' => '', 'outcomes' => [], 'grade' => '8', 'subject' => 'Mathematics', 'chapter' => 'C', 'level' => ['avg_sentence_words' => 14, 'style' => ''], 'curriculum' => ['name' => '', 'excerpt' => '']];
        $calls = [];
        $v2 = new VisualEngineV2(new \App\Services\VideoGeneration\EngineReadiness(), $this->runner($calls, ['check' => ['results' => []]]));
        $plan = ['scenes' => [$this->scene(['id' => 's1']), $this->scene(['id' => 's2', 'role' => 'worked_example'])]];
        $codes = array_column((new PlanValidator(v2: $v2))->validate($plan, $brief, ['whiteboard', '2d'])['issues'], 'code');
        $this->assertNotContains('duplicate_concept', $codes);
    }

    public function test_words_are_bound_through_the_engine(): void
    {
        $calls = [];
        $bound = ['version' => 2, 'panels' => [['id' => 'a', 'enter' => ['sentence' => 1, 'token' => 3]]]];
        $answers = ['bind' => ['results' => [['id' => 's2', 'scene' => $bound, 'report' => [['path' => 'panels[0].enter', 'resolved' => true]]]]]];
        $v2 = new VisualEngineV2(new \App\Services\VideoGeneration\EngineReadiness(), $this->runner($calls, $answers));
        $out = $v2->bind('s2', ['version' => 2], [['text' => 'Add them.', 'tokens' => [['i' => 0, 'text' => 'Add', 'start' => 0.1, 'end' => 0.3]], 'start' => 0]]);
        $this->assertSame($bound, $out['scene']);
        $this->assertSame([['text' => 'Add them.', 'tokens' => [['i' => 0, 'text' => 'Add', 'start' => 0.1, 'end' => 0.3]]]], $calls[0][1]['items'][0]['sentences']);
    }

    public function test_a_v2_scene_is_normalised_into_the_plan_shape(): void
    {
        $generator = new PlanGenerator($this->createStub(Completer::class), $this->createStub(SourceLoader::class));
        $state = new ReflectionProperty($generator, 'v2Modes');
        $state->setValue($generator, ['whiteboard', '2d']);

        $scene = $generator->normalize([
            'title' => 'Practice', 'role' => 'practice', 'narration' => 'What is 3/4 + 1/6? Pause the video and think about it. First make both twelfths.',
            'visual' => ['template' => 'scene_v2', 'description' => 'The solution appears', 'params' => ['layout' => ['preset' => 'full'], 'panels' => [['id' => 'a', 'component' => 'maths.worked_steps', 'params' => ['lines' => []], 'enter' => ['sentence' => 2, 'say' => 'twelfths']]]]],
            'voice_direction' => ['pauses' => [['after_sentence' => 1, 'ms' => 7000]]],
        ], ['concept_ids' => [7], 'outcome_codes' => []], 's5');

        $this->assertSame('practice', $scene['role']);
        $this->assertSame('scene_v2', $scene['visual']['template']);
        $this->assertSame(2, $scene['visual']['params']['version'], 'version is defaulted');
        $this->assertSame('twelfths', $scene['visual']['params']['panels'][0]['enter']['say'], 'the spoken phrase is kept for the bind step');
        $this->assertSame([3], array_column($scene['visual']['animation_sequence'], 'at_sentence'));
        $this->assertSame(7000, $scene['voice_direction']['pauses'][0]['ms'], 'a practice scene may hold a long thinking pause');

        $teach = $generator->normalize(['title' => 'T', 'role' => 'teach', 'narration' => 'One sentence here.', 'visual' => ['params' => [], 'description' => 'd'], 'voice_direction' => ['pauses' => [['after_sentence' => 1, 'ms' => 7000]]]], [], 's6');
        $this->assertSame(1500, $teach['voice_direction']['pauses'][0]['ms'], 'other scenes keep the usual cap');
    }

    public function test_the_real_planner_describes_checks_and_binds_scenes(): void
    {
        $v2 = new VisualEngineV2();
        if (!$v2->available() || !(new \App\Services\VideoGeneration\EngineReadiness())->node()) {
            $this->markTestSkipped('The video engine is not deployed here.');
        }
        $digest = $v2->digest(['visualStyle' => 'hybrid_2d_3d']);
        $this->assertStringContainsString('maths.number_line', $digest['text']);
        $this->assertStringNotContainsString('legacy.scene', $digest['text']);
        $this->assertStringContainsString('triptych', $digest['layouts']);
        $whiteboardOnly = $v2->digest(['visualStyle' => 'diagram_whiteboard']);
        $this->assertStringNotContainsString('three.fraction_solids', $whiteboardOnly['text'], 'no 3D component for a 2D style');

        $good = $this->scene();
        $good['visual']['params'] = ['version' => 2, 'layout' => ['preset' => 'full'], 'panels' => [
            ['id' => 'op', 'component' => 'maths.fraction_operation', 'params' => ['a' => '3/4', 'b' => '1/6', 'op' => '+', 'result' => '11/12'], 'enter' => ['sentence' => 0]],
        ]];
        $bad = $good;
        $bad['id'] = 's3';
        $bad['visual']['params']['panels'][0]['params']['result'] = '5/6';
        $issues = $v2->check([$good, $bad], ['whiteboard', '2d']);
        $this->assertSame(['s3'], array_values(array_unique(array_column(array_filter($issues, fn ($i) => $i['severity'] === 'error'), 'scene'))), 'only the scene with the wrong sum is blocked');
    }
}
