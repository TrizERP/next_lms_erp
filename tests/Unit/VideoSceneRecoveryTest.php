<?php

namespace Tests\Unit;

use App\Services\CoursePresentation\SourceLoader;
use App\Services\StudyDeck\Contracts\Completer;
use App\Services\VideoGeneration\PlanGenerator;
use App\Services\VideoGeneration\SceneMatcher;
use RuntimeException;
use Tests\TestCase;

/** A scene the model loses, renumbers or cuts off must cost only that scene, for any subject, standard or chapter. */
class VideoSceneRecoveryTest extends TestCase
{
    private function scene(int $n, string $title, string $narration = 'This is spoken. And this is too.'): array
    {
        return ['number' => $n, 'title' => $title, 'narration' => $narration, 'concept_ids' => [1], 'visual' => ['template' => 'concept_intro', 'params' => []]];
    }

    private function expected(): array
    {
        return [['number' => 4, 'title' => 'Alpha'], ['number' => 5, 'title' => 'Beta'], ['number' => 6, 'title' => 'Gamma']];
    }

    public function test_exact_numbers_match(): void
    {
        $r = SceneMatcher::match([$this->scene(4, 'Alpha'), $this->scene(6, 'Gamma')], $this->expected());
        $this->assertSame([4, 6], array_keys($r['matched']));
        $this->assertSame([5], $r['missing']);
    }

    public function test_group_local_numbering_is_understood(): void
    {
        $r = SceneMatcher::match([$this->scene(1, 'x1'), $this->scene(2, 'x2'), $this->scene(3, 'x3')], $this->expected());
        $this->assertSame([], $r['missing']);
        $this->assertSame('x2', $r['matched'][5]['title']);
    }

    public function test_titles_match_when_numbers_are_missing_or_wrong(): void
    {
        $r = SceneMatcher::match([$this->scene(0, 'beta!'), $this->scene(9, 'GAMMA')], $this->expected());
        $this->assertSame([5, 6], array_keys($r['matched']));
        $this->assertSame([4], $r['missing']);
    }

    public function test_unnumbered_scenes_are_paired_in_order_only_when_the_counts_agree(): void
    {
        $r = SceneMatcher::match([$this->scene(0, 'p'), $this->scene(0, 'q'), $this->scene(0, 'r')], $this->expected());
        $this->assertSame([], $r['missing']);
        $this->assertSame('q', $r['matched'][5]['title']);
        $guess = SceneMatcher::match([$this->scene(0, 'p'), $this->scene(0, 'q')], $this->expected());
        $this->assertSame([4, 5, 6], $guess['missing'], 'two unnamed scenes for three slots is a guess, so all are asked for again');
    }

    public function test_a_scene_without_narration_is_missing_not_accepted(): void
    {
        $r = SceneMatcher::match([$this->scene(4, 'Alpha', '  ')], $this->expected());
        $this->assertSame([], $r['matched']);
        $this->assertSame([4, 5, 6], $r['missing']);
    }

    public function test_reply_shapes(): void
    {
        $this->assertCount(2, SceneMatcher::scenesIn(['scenes' => [$this->scene(1, 'a'), $this->scene(2, 'b')]]));
        $this->assertCount(2, SceneMatcher::scenesIn([$this->scene(1, 'a'), $this->scene(2, 'b')]));
        $this->assertCount(1, SceneMatcher::scenesIn($this->scene(1, 'a')));
        $keyed = SceneMatcher::scenesIn(['scenes' => ['4' => ['title' => 'a', 'narration' => 'x.'], '5' => ['title' => 'b', 'narration' => 'y.']]]);
        $this->assertSame([4, 5], array_column($keyed, 'number'));
        $this->assertSame([], SceneMatcher::scenesIn([]));
    }

    // ---- PlanGenerator::author -------------------------------------------------------------------------------------------------

    /** @param list<string> $replies */
    private function runAuthor(array $replies, int $count = 3): array
    {
        $completer = new class($replies) implements Completer {
            public int $calls = 0;
            public array $prompts = [];

            public function __construct(private array $replies)
            {
            }

            public function complete(string $system, string $prompt, int $maxTokens = 16000): string
            {
                $this->calls++;
                $this->prompts[] = $prompt;

                return array_shift($this->replies) ?? '{"scenes":[]}';
            }
        };
        $generator = new PlanGenerator($completer, $this->createMock(SourceLoader::class));
        $brief = ['concepts' => [['id' => 1, 'name' => 'Idea', 'definition' => 'An idea.', 'difficulty' => 'easy', 'evidence' => [], 'examples' => [], 'misconceptions' => []]],
            'level' => ['avg_sentence_words' => 12, 'style' => 'Simple.'], 'outcomes' => [], 'textbook' => 'An idea.', 'evidence_text' => '', 'topics' => [], 'grade' => '9', 'subject' => 'Anything', 'curriculum' => ['name' => '', 'excerpt' => '']];
        $chunk = [];
        for ($i = 1; $i <= $count; $i++) {
            $chunk[] = ['title' => 'Scene ' . $i, 'role' => 'teach', 'template' => 'concept_intro', 'concept_ids' => [1], 'outcome_codes' => [], 'revisits' => []];
        }
        $outline = ['title' => 'T', 'summary' => '', 'scenes' => $chunk];
        $m = new \ReflectionMethod($generator, 'author');
        $m->setAccessible(true);
        $out = $m->invoke($generator, $brief, ['language' => 'en-IN'], $outline, $chunk, 0, []);

        return [$out, $completer];
    }

    private function reply(array $numbers): string
    {
        return json_encode(['scenes' => array_map(fn ($n) => $this->scene($n, 'Scene ' . $n), $numbers)]);
    }

    public function test_an_empty_first_reply_is_asked_again_instead_of_failing(): void
    {
        [$out, $c] = $this->runAuthor(['{"scenes":[]}', $this->reply([1, 2, 3])]);
        $this->assertCount(3, $out);
        $this->assertSame(2, $c->calls);
    }

    public function test_only_the_missing_scene_is_written_again_and_finished_scenes_are_kept(): void
    {
        [$out, $c] = $this->runAuthor([$this->reply([1, 3]), $this->reply([2])]);
        $this->assertSame(['s1', 's2', 's3'], array_column($out, 'id'));
        $this->assertSame(2, $c->calls);
        $this->assertStringContainsString('"title":"Scene 2"', $c->prompts[1]);
        $this->assertStringNotContainsString('"title":"Scene 1"', explode('Write ONLY these scenes', $c->prompts[1])[1] ?? '');
    }

    public function test_a_scene_the_model_keeps_losing_is_asked_for_alone_before_the_run_fails(): void
    {
        [$out, $c] = $this->runAuthor([$this->reply([1]), $this->reply([2]), $this->reply([3])]);
        $this->assertCount(3, $out);
        $this->assertSame(3, $c->calls);
    }

    public function test_it_fails_clearly_only_after_every_attempt(): void
    {
        try {
            $this->runAuthor([$this->reply([1]), '{"scenes":[]}', '{"scenes":[]}']);
            $this->fail('A scene that is never written must fail the run.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not write scene 2', $e->getMessage());
        }
    }
}
