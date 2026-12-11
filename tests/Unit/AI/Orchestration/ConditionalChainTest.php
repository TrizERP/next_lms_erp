<?php

namespace Tests\Unit\AI\Orchestration;

use App\Domain\AI\Orchestration\TaskDecomposer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * "If attendance is low then forecast fee default risk" used to fail planning with a dependency cycle, because the
 * conditional chain linked a collector to a synthesizer that already depended on it. No database is touched here.
 */
final class ConditionalChainTest extends TestCase
{
    private function decomposer(): TaskDecomposer
    {
        return (new ReflectionClass(TaskDecomposer::class))->newInstanceWithoutConstructor();
    }

    private function task(string $id, array $deps = []): array
    {
        return ['task_id' => $id, 'depends_on' => $deps, 'execution_mode' => $deps ? 'sequential' : 'parallel', 'condition' => []];
    }

    public function test_synthesizer_in_the_middle_no_longer_creates_a_cycle(): void
    {
        // Exact shape that failed live: task_3 (synthesizer) depends on later collectors task_4..6.
        $tasks = [
            $this->task('t1'),
            $this->task('t2'),
            $this->task('t3', ['t1', 't2', 't4', 't5', 't6']),
            $this->task('t4'),
            $this->task('t5'),
            $this->task('t6'),
        ];

        $d = $this->decomposer();
        $out = $d->applyConditionalChain($tasks);
        $d->validateDag($out); // would throw on a cycle

        $this->assertSame([], $out[0]['depends_on']);
        $this->assertSame(['t1'], $out[1]['depends_on']);
        $this->assertSame('conditional', $out[1]['execution_mode']);
        $this->assertSame(['t2'], $out[3]['depends_on'], 'skips the synthesizer, chains to the previous root');
        $this->assertSame(['t1', 't2', 't4', 't5', 't6'], $out[2]['depends_on'], 'synthesizer untouched');
        $this->assertSame('tasks.t1.status', $out[1]['condition'][0]['field']);
    }

    public function test_independent_tasks_are_chained_in_order(): void
    {
        $out = $this->decomposer()->applyConditionalChain([$this->task('a'), $this->task('b'), $this->task('c')]);

        $this->assertSame([], $out[0]['depends_on']);
        $this->assertSame(['a'], $out[1]['depends_on']);
        $this->assertSame(['b'], $out[2]['depends_on']);
    }

    public function test_a_chain_that_would_still_cycle_falls_back_to_the_original_plan(): void
    {
        // t1 (root) is depended on by nobody; t2 depends on t3 which is a root -> chaining t3 to t1 stays acyclic,
        // so force a cycle with an already-cyclic input to prove the fallback returns it unchanged.
        $cyclic = [$this->task('a', ['b']), $this->task('b', ['a'])];

        $this->assertSame($cyclic, $this->decomposer()->applyConditionalChain($cyclic));
    }
}
