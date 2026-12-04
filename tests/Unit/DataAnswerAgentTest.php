<?php

namespace Tests\Unit;

use App\Domain\AI\Configuration\ResolvedAiConfiguration;
use App\Domain\AI\Conversation\DataAnswerAgent;
use App\Domain\AI\Support\ModelClient;
use App\Mcp\AbstractMcpTool;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use PHPUnit\Framework\TestCase;

/**
 * The data agent answers from tool output only. A scripted model stands in for the provider, so these tests check what
 * the agent does with what a model says: which tools it will run, what it will not, and what it lets through.
 */
class DataAnswerAgentTest extends TestCase
{
    private function scope(bool $admin = true): McpRequestContext
    {
        return new McpRequestContext(7, $admin ? 'admin' : 'staff', 1, [1], $admin ? 1 : 5, 1, 2026, null, $admin, false);
    }

    /** @param array<int, array<string,mixed>|null> $script */
    private function model(array $script): ModelClient
    {
        return new class($script) implements ModelClient {
            public int $calls = 0;
            /** @var array<int,string> */
            public array $prompts = [];
            /** @var array<int,string> */
            public array $systems = [];

            public function __construct(private array $script)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function forInstitute(int|string|null $subInstituteId): static
            {
                return $this;
            }

            public function withConfiguration(ResolvedAiConfiguration $configuration): static
            {
                return $this;
            }

            public function defaultModel(): string
            {
                return 'fake';
            }

            public function chat(array $messages, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null, bool $expectJson = false, ?int $timeout = null): ?string
            {
                return null;
            }

            public function stream(array $messages, callable $onDelta, ?string $model = null, ?int $maxTokens = null, ?float $temperature = null): ?string
            {
                return null;
            }

            public function json(array $messages, ?string $model = null, int $maxTokens = 900, float $temperature = 0.0): ?array
            {
                $this->systems[] = $messages[0]['content'];
                $this->prompts[] = $messages[1]['content'];

                return $this->script[$this->calls++] ?? null;
            }
        };
    }

    /**
     * @param  array<string, array{read_only?:bool, roles?:array<int,string>, result?:mixed}>  $tools
     */
    private function registry(array $tools, array &$executed = []): ToolRegistry
    {
        $objects = [];

        foreach ($tools as $name => $spec) {
            $tool = $this->createMock(AbstractMcpTool::class);
            $tool->method('definition')->willReturn([
                'name' => $name,
                'description' => 'Students fees subject class '.$name,
                'input_schema' => ['type' => 'object', 'properties' => ['standard_id' => ['type' => 'integer']]],
                'annotations' => ['read_only' => $spec['read_only'] ?? true, 'allowed_roles' => $spec['roles'] ?? ['admin', 'staff']],
            ]);
            $objects[] = $tool;
        }

        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('tools')->willReturn($objects);
        $registry->method('execute')->willReturnCallback(function (string $name, array $arguments) use ($tools, &$executed) {
            $executed[] = [$name, $arguments];

            return ['mode' => 'execute', 'result' => $tools[$name]['result'] ?? []];
        });

        return $registry;
    }

    private function agent(ToolRegistry $registry, ModelClient $model, bool $admin = true): DataAnswerAgent
    {
        $check = $this->createMock(AdministratorCheck::class);
        $check->method('isAdministrator')->willReturn($admin);

        return new DataAnswerAgent($registry, $model, null, $check);
    }

    public function test_it_reads_a_tool_and_answers_from_what_came_back(): void
    {
        $executed = [];
        $registry = $this->registry(['academics.subjects' => ['result' => ['count' => 18, 'subjects' => [['subject_name' => 'Science']]]]], $executed);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'academics.subjects', 'arguments' => ['standard_id' => 39]],
            ['action' => 'final', 'headline' => 'There are 18 subjects in Standard 6.'],
        ]);

        $out = $this->agent($registry, $model)->answer('how many subjects in standard 6', [], $this->scope());

        $this->assertSame('There are 18 subjects in Standard 6.', $out['headline']);
        $this->assertSame(['academics.subjects'], $out['tools']);
        $this->assertTrue($out['verified']);
        $this->assertSame([['academics.subjects', ['standard_id' => 39]]], $executed);
        $this->assertStringContainsString('"count":18', $model->prompts[1], 'the tool result is shown to the model for the next step');
    }

    public function test_a_tool_that_is_not_in_the_list_is_not_run(): void
    {
        $executed = [];
        $registry = $this->registry(['academics.subjects' => []], $executed);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'fees.send_reminders', 'arguments' => []],
            ['action' => 'final', 'headline' => 'I cannot do that.'],
        ]);

        $this->agent($registry, $model)->answer('subject list', [], $this->scope());

        $this->assertSame([], $executed);
        $this->assertStringContainsString('not in the list', $model->prompts[1]);
    }

    public function test_a_tool_that_can_change_data_is_never_offered(): void
    {
        $executed = [];
        $registry = $this->registry(['students.update_record' => ['read_only' => false]], $executed);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'students.update_record', 'arguments' => []],
            ['action' => 'final', 'headline' => 'No.'],
        ]);

        $this->agent($registry, $model)->answer('update the student record', [], $this->scope());

        $this->assertSame([], $executed);
        $this->assertStringNotContainsString('students.update_record —', $model->systems[0]);
    }

    public function test_an_admin_only_tool_is_not_offered_to_a_member_of_staff(): void
    {
        $executed = [];
        $registry = $this->registry(['fees.position' => ['roles' => ['admin'], 'result' => ['pending' => 5000]]], $executed);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'fees.position', 'arguments' => []],
            ['action' => 'final', 'headline' => 'You cannot see fees.'],
        ]);

        $this->agent($registry, $model, admin: false)->answer('fees pending', [], $this->scope(false));

        $this->assertSame([], $executed, 'the tool never reaches the model, so it cannot be called');
        $this->assertStringContainsString('no data tool looks relevant', $model->systems[0]);
    }

    public function test_a_figure_that_is_not_in_the_data_gets_one_correction_round(): void
    {
        $registry = $this->registry(['fees.position' => ['result' => ['pending' => 396664, 'students' => 1383]]]);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'fees.position', 'arguments' => []],
            ['action' => 'final', 'headline' => 'Pending fees are 9,99,999.'],
            ['action' => 'final', 'headline' => 'Pending fees are 396664.'],
        ]);

        $out = $this->agent($registry, $model)->answer('fees pending', [], $this->scope());

        $this->assertSame('Pending fees are 396664.', $out['headline']);
        $this->assertTrue($out['verified']);
        $this->assertStringContainsString('9,99,999', $model->prompts[2], 'the model is told which figure is unsupported');
    }

    public function test_a_figure_still_unsupported_after_the_correction_is_flagged_not_hidden(): void
    {
        $registry = $this->registry(['fees.position' => ['result' => ['pending' => 396664]]]);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'fees.position', 'arguments' => []],
            ['action' => 'final', 'headline' => 'Pending fees are 777777.'],
            ['action' => 'final', 'headline' => 'Pending fees are 777777.'],
        ]);

        $out = $this->agent($registry, $model)->answer('fees pending', [], $this->scope());

        $this->assertFalse($out['verified']);
    }

    public function test_a_sum_or_count_of_the_data_is_not_called_unsupported(): void
    {
        $registry = $this->registry(['students.strength' => ['result' => ['classes' => [['name' => 'A', 'students' => 150], ['name' => 'B', 'students' => 170]]]]]);
        $model = $this->model([
            ['action' => 'call', 'tool' => 'students.strength', 'arguments' => []],
            ['action' => 'final', 'headline' => 'There are 320 students across 2 classes.', 'details' => '150 + 170 = 320'],
        ]);

        $out = $this->agent($registry, $model)->answer('how many students in total', [], $this->scope());

        $this->assertTrue($out['verified']);
        $this->assertSame(2, $model->calls, 'no correction round was needed: one call, one answer');
    }

    public function test_table_rows_with_figures_not_in_the_data_are_dropped(): void
    {
        $registry = $this->registry(['students.strength' => ['result' => ['classes' => [['name' => 'A', 'students' => 150], ['name' => 'B', 'students' => 170], ['name' => 'C', 'students' => 190]]]]]);
        $final = ['action' => 'final', 'headline' => 'Three classes.', 'table' => ['title' => 'Strength', 'rows' => [
            ['label' => 'A', 'values' => ['Students' => '150']],
            ['label' => 'B', 'values' => ['Students' => '170']],
            ['label' => 'C', 'values' => ['Students' => '190']],
            ['label' => 'D', 'values' => ['Students' => '999']],
        ]]];
        // The unsupported 999 also triggers the correction round; the model repeats itself.
        $model = $this->model([['action' => 'call', 'tool' => 'students.strength', 'arguments' => []], $final, $final]);

        $out = $this->agent($registry, $model)->answer('students per class', [], $this->scope());

        $this->assertSame(['A', 'B', 'C'], array_column($out['table']['rows'], 'label'));
    }

    public function test_a_table_that_is_mostly_invented_is_dropped_whole(): void
    {
        $registry = $this->registry(['students.strength' => ['result' => ['classes' => [['name' => 'A', 'students' => 150]]]]]);
        $final = ['action' => 'final', 'headline' => 'Classes.', 'table' => ['title' => 'x', 'rows' => [
            ['label' => 'A', 'values' => ['Students' => '150']],
            ['label' => 'B', 'values' => ['Students' => '888']],
            ['label' => 'C', 'values' => ['Students' => '777']],
        ]]];
        $model = $this->model([['action' => 'call', 'tool' => 'students.strength', 'arguments' => []], $final, $final]);

        $out = $this->agent($registry, $model)->answer('students per class', [], $this->scope());

        $this->assertNull($out['table']);
    }

    public function test_a_general_question_is_answered_without_tools_and_marked_general(): void
    {
        $registry = $this->registry(['students.directory' => []]);
        $model = $this->model([['action' => 'final', 'headline' => 'The capital of Japan is Tokyo.', 'general' => true]]);

        $out = $this->agent($registry, $model)->answer('what is the capital of Japan', [], $this->scope());

        $this->assertTrue($out['general']);
        $this->assertSame([], $out['tools']);
    }

    public function test_it_stops_after_four_tool_calls_and_asks_for_the_answer(): void
    {
        $executed = [];
        $registry = $this->registry(['academics.subjects' => ['result' => ['count' => 1]]], $executed);
        $call = ['action' => 'call', 'tool' => 'academics.subjects', 'arguments' => []];
        $model = $this->model([$call, $call, $call, $call, $call, ['action' => 'final', 'headline' => 'One subject.']]);

        $out = $this->agent($registry, $model)->answer('subjects', [], $this->scope());

        $this->assertCount(4, $executed);
        $this->assertSame('One subject.', $out['headline']);
        $this->assertStringContainsString('MUST answer now', $model->systems[4]);
    }

    public function test_a_model_that_returns_nothing_gives_no_answer(): void
    {
        $registry = $this->registry(['academics.subjects' => []]);

        $this->assertNull($this->agent($registry, $this->model([null]))->answer('subjects', [], $this->scope()));
    }

    public function test_a_failing_tool_is_reported_to_the_model_not_thrown(): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $tool = $this->createMock(AbstractMcpTool::class);
        $tool->method('definition')->willReturn(['name' => 'academics.subjects', 'description' => 'subjects', 'input_schema' => [], 'annotations' => ['read_only' => true, 'allowed_roles' => ['admin', 'staff']]]);
        $registry->method('tools')->willReturn([$tool]);
        $registry->method('execute')->willThrowException(new \RuntimeException('database is down'));
        $model = $this->model([
            ['action' => 'call', 'tool' => 'academics.subjects', 'arguments' => []],
            ['action' => 'final', 'headline' => 'I could not read the subjects.'],
        ]);

        $out = $this->agent($registry, $model)->answer('subjects', [], $this->scope());

        $this->assertSame('I could not read the subjects.', $out['headline']);
        $this->assertStringContainsString('the tool failed', $model->prompts[1]);
    }
}
