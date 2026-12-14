<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\SceneOrder;
use PHPUnit\Framework\TestCase;

/** Textbook order is restored for any chapter without rewriting a scene. */
class VideoSceneOrderTest extends TestCase
{
    private function s(string $id, array $concepts, bool $revisits = false): array
    {
        return ['id' => $id, 'concept_ids' => $concepts, 'revisit' => $revisits];
    }

    private function order(array $scenes): array
    {
        $orderOf = array_flip(range(0, 19)); // concept id n sits at position n
        [$out, $moved] = SceneOrder::byTextbook($scenes, $orderOf, fn ($s) => $s['revisit']);

        return [array_column($out, 'id'), $moved];
    }

    public function test_an_order_that_already_follows_the_textbook_is_left_alone(): void
    {
        [$ids, $moved] = $this->order([$this->s('a', []), $this->s('b', [1]), $this->s('c', [5]), $this->s('d', [4]), $this->s('e', [])]);
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $ids, 'one position back is within the tolerance');
        $this->assertSame([], $moved);
    }

    public function test_a_topic_taught_too_late_moves_with_its_worked_example_and_check(): void
    {
        $scenes = [$this->s('hook', []), $this->s('t1', [10]), $this->s('w1', [10], true), $this->s('t2', [1]), $this->s('w2', [1], true), $this->s('t3', [14]), $this->s('recap', [], true)];
        [$ids, $moved] = $this->order($scenes);
        $this->assertSame(['hook', 't2', 'w2', 't1', 'w1', 't3', 'recap'], $ids);
        $this->assertContains('t2', $moved);
    }

    public function test_hook_and_recap_stay_put_and_nothing_is_lost(): void
    {
        $scenes = [$this->s('hook', []), $this->s('t1', [12]), $this->s('t2', [2]), $this->s('t3', [7]), $this->s('recap', [], true)];
        [$ids] = $this->order($scenes);
        $this->assertSame(['hook', 't2', 't3', 't1', 'recap'], $ids);
        $this->assertCount(5, array_unique($ids));
    }

    public function test_equal_positions_keep_their_order_and_short_plans_are_not_touched(): void
    {
        [$ids] = $this->order([$this->s('hook', []), $this->s('t1', [9]), $this->s('t2', [9]), $this->s('t3', [1]), $this->s('recap', [], true)]);
        $this->assertSame(['hook', 't3', 't1', 't2', 'recap'], $ids);
        [$short] = $this->order([$this->s('a', [9]), $this->s('b', [1]), $this->s('c', [], true)]);
        $this->assertSame(['a', 'b', 'c'], $short);
    }
}
