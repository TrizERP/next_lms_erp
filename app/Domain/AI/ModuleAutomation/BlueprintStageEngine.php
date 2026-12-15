<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Mcp\McpRequestContext;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Executes an approved blueprint ONE AGENT PER STAGE, with the same `runStep()` contract every module pipeline has, so
 * the existing PipelineStageRunner gives it durable checkpoints, hand-offs, resume, locking, diagnosis and approval
 * status. There is no second orchestrator here: this class only knows what each generated agent does.
 *
 * Safety rules enforced in code, not by convention:
 *  - every read is `WHERE sub_institute_id = ?` (the run's institute); a table without that column is refused;
 *  - an agent only receives what the previous agent produced, and a missing hand-off key stops the run;
 *  - the writer runs only for a draft whose fingerprint an administrator approved, and writes a given draft once.
 */
final class BlueprintStageEngine
{
    public const ROW_CAP = 500;
    public readonly string $module;

    /**
     * @param array<string, mixed> $blueprint
     * @param Closure(string): bool|null $isApproved fingerprint => approved by an administrator for this institute
     * @param Closure(int, string): void|null $fault   test hook: may throw to simulate a failing agent
     */
    public function __construct(
        private readonly array $blueprint,
        private readonly ConnectionInterface $db,
        private readonly ?Closure $isApproved = null,
        private readonly ?Closure $fault = null,
        private readonly string $automationId = 'preview',
    ) {
        $this->module = 'gen_' . preg_replace('/[^a-z0-9]/', '', strtolower((string) ($blueprint['module'] ?? 'x')));
    }

    public function stateKey(int $inst, string $runId): string
    {
        return 'bp_stage:' . $this->automationId . ':' . $inst . ':' . preg_replace('/[^a-f0-9-]/', '', $runId);
    }

    /** @return array<int, string> the agent names in order, 1-based */
    public function names(): array
    {
        $names = array_map(static fn ($a) => (string) $a['name'], array_values((array) $this->blueprint['agents']));

        return $names === [] ? [] : array_combine(range(1, count($names)), $names);
    }

    /** @return array<string, mixed> */
    public function runStep(int $inst, McpRequestContext $ctx, int $n, array $options = []): array
    {
        $agents = array_values((array) $this->blueprint['agents']);
        $count = count($agents);
        if ($n === 1) {
            $state = ['run_id' => (string) Str::uuid(), 'inst' => $inst, 'user' => $ctx->userId, 'outputs' => [], 'next_step' => 1];
        } else {
            $state = Cache::get($this->stateKey($inst, (string) ($options['run_id'] ?? '')));
            if (! is_array($state) || (int) ($state['inst'] ?? 0) !== $inst || ($state['user'] ?? null) !== $ctx->userId) {
                return ['success' => false, 'error' => 'This run was not found or has expired. Start again from Agent 1.'];
            }
            if (($state['next_step'] ?? null) !== $n) {
                return ['success' => false, 'error' => "Agent {$n} cannot run yet: the pipeline expects Agent " . ($state['next_step'] ?? '?') . ' next.', 'run_id' => $state['run_id']];
            }
        }
        if ($n < 1 || $n > $count) {
            return ['success' => false, 'error' => 'There is no such stage in this run.', 'run_id' => $state['run_id']];
        }

        $agent = $agents[$n - 1];
        $prev = $n > 1 ? (array) ($state['outputs'][$n - 1] ?? []) : [];
        $missing = array_values(array_filter((array) $agent['requires'], static fn ($k) => ! array_key_exists($k, $prev)));
        if ($missing !== []) {
            return ['success' => false, 'run_id' => $state['run_id'], 'error' => sprintf('The hand-off to %s is incomplete: it did not receive %s from the previous agent.', $agent['name'], implode(', ', $missing))];
        }

        try {
            if ($this->fault !== null) {
                ($this->fault)($n, (string) $agent['role']);
            }
            $out = $this->execute($agent, $inst, $prev, $options);
        } catch (RuntimeException $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'run_id' => $state['run_id']];
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage(), 'run_id' => $state['run_id']];
        }

        $state['outputs'][$n] = $out['produced'];
        $state['next_step'] = $n < $count ? $n + 1 : null;
        Cache::put($this->stateKey($inst, $state['run_id']), $state, 3600);

        $next = $n < $count ? $agents[$n] : null;

        return [
            'success' => true,
            'run_id' => $state['run_id'],
            'step_result' => [
                'step' => $n, 'agent_id' => $agent['key'], 'agent_name' => $agent['name'],
                'summary' => $out['summary'],
                'output' => ['message' => $out['summary']] + $out['public'],
            ],
            'next' => $next ? ['agent' => $n + 1, 'name' => $next['name'], 'message' => 'Next: ' . $next['name']] : null,
            'handoff' => ['valid' => true],
            'report_complete' => $n === $count,
            'final' => $n === $count ? ['headline' => $out['summary']] : null,
            'summary' => $n === $count ? ['headline' => $out['summary']] : null,
        ];
    }

    /** @return array{produced: array<string, mixed>, public: array<string, mixed>, summary: string} */
    private function execute(array $agent, int $inst, array $in, array $options): array
    {
        return match ($agent['role']) {
            'reader' => $this->read($agent, $inst, $options),
            'analyst' => $this->analyse($agent, $in),
            'drafter' => $this->draft($agent, $in),
            'approval' => $this->approval($agent, $inst, $in),
            'writer' => $this->write($agent, $inst, $in),
            default => throw new RuntimeException("Agent role '{$agent['role']}' is not supported."),
        };
    }

    private function read(array $agent, int $inst, array $options): array
    {
        $cap = max(1, min(self::ROW_CAP, (int) ($options['limit'] ?? self::ROW_CAP)));
        $tables = [];
        $records = [];
        $total = 0;
        foreach ((array) $agent['reads'] as $t) {
            $meta = $this->tableMeta($t);
            if (($meta['tenant_column'] ?? null) === null) {
                throw new RuntimeException("Table {$t} has no tenant column, so it cannot be limited to one institute. Nothing was read.");
            }
            $q = $this->db->table($t)->where($meta['tenant_column'], $inst);
            $rows = $q->limit($cap)->get()->map(static fn ($r) => (array) $r)->all();
            $n = (int) $this->db->table($t)->where($meta['tenant_column'], $inst)->count();
            $tables[$t] = ['rows' => $n, 'read' => count($rows)];
            $records[$t] = $rows;
            $total += $n;
        }
        if ($total === 0) {
            throw new RuntimeException('There is no data for this agent to work on: no records exist for this institute in ' . implode(', ', (array) $agent['reads']) . '.');
        }

        return ['produced' => ['tables' => $tables, 'records' => $records], 'public' => ['tables' => $tables, 'records_received' => $total], 'summary' => sprintf('Read %d record(s) from %d table(s).', $total, count($tables))];
    }

    private function analyse(array $agent, array $in): array
    {
        $findings = [];
        foreach ((array) $in['records'] as $table => $rows) {
            $nulls = [];
            $group = [];
            $focus = $agent['focus'][$table] ?? null;
            foreach ($rows as $r) {
                foreach ($r as $col => $v) {
                    if ($v === null || $v === '') {
                        $nulls[$col] = ($nulls[$col] ?? 0) + 1;
                    }
                }
                if ($focus !== null) {
                    $k = (string) ($r[$focus] ?? '(blank)');
                    $group[$k] = ($group[$k] ?? 0) + 1;
                }
            }
            arsort($nulls);
            arsort($group);
            $findings[] = [
                'table' => $table, 'rows' => (int) ($in['tables'][$table]['rows'] ?? count($rows)), 'analysed' => count($rows),
                'missing_values' => array_slice($nulls, 0, 5, true), 'focus_column' => $focus, 'breakdown' => array_slice($group, 0, 10, true),
            ];
        }

        return ['produced' => ['findings' => $findings], 'public' => ['findings' => count($findings)], 'summary' => sprintf('Analysed %d table(s).', count($findings))];
    }

    private function draft(array $agent, array $in): array
    {
        $lines = [];
        foreach ((array) $in['findings'] as $f) {
            $part = sprintf('%s: %d record(s)', $f['table'], $f['rows']);
            if ($f['breakdown'] !== []) {
                $b = [];
                foreach ($f['breakdown'] as $k => $c) {
                    $b[] = "{$k} {$c}";
                }
                $part .= ' by ' . $f['focus_column'] . ' (' . implode(', ', $b) . ')';
            }
            if ($f['missing_values'] !== []) {
                $part .= '; most often missing: ' . implode(', ', array_keys($f['missing_values']));
            }
            $lines[] = $part;
        }
        $draft = ['title' => ucwords(str_replace('_', ' ', (string) $this->blueprint['module'])) . ' automation report', 'summary' => implode("\n", $lines), 'instruction' => (string) $this->blueprint['instruction']];
        $fp = sha1(json_encode($draft));

        return ['produced' => ['draft' => $draft, 'fingerprint' => $fp], 'public' => ['draft' => $draft, 'payload_fingerprint' => $fp], 'summary' => 'Drafted a report of ' . count($lines) . ' section(s).'];
    }

    private function approval(array $agent, int $inst, array $in): array
    {
        $fp = (string) $in['fingerprint'];
        $ok = $this->isApproved !== null && ($this->isApproved)($fp);
        $target = (string) ($this->blueprint['output_target']['table'] ?? '');
        if (! $ok) {
            return ['produced' => ['approved_draft' => null, 'fingerprint' => $fp] + ['draft' => $in['draft']], 'public' => [
                'awaiting_approval' => true, 'payload_fingerprint' => $fp, 'enabled_channels' => [$target], 'records_received' => 1, 'draft' => $in['draft'],
                'message' => "This draft will be stored in {$target} only after an administrator approves it.",
            ], 'summary' => 'Waiting for an administrator to approve the draft.'];
        }

        return ['produced' => ['approved_draft' => $in['draft'], 'fingerprint' => $fp], 'public' => ['approved' => true], 'summary' => 'The draft was approved.'];
    }

    private function write(array $agent, int $inst, array $in): array
    {
        $fp = (string) $in['fingerprint'];
        $draft = $in['approved_draft'];
        if (! is_array($draft) || ! ($this->isApproved !== null && ($this->isApproved)($fp))) {
            // The orchestrator keeps going past a stage that waits for a person, so an unapproved draft is a clean no-op here:
            // nothing is written, and the run stays "awaiting approval" until the approval stage passes on the next pass.
            return ['produced' => ['stored' => 0], 'public' => ['stored' => 0, 'waiting_for_approval' => true], 'summary' => 'Nothing was stored: the draft is waiting for an administrator\'s approval.'];
        }
        $target = (array) $this->blueprint['output_target'];
        $table = (string) $target['table'];
        $meta = $this->tableMeta($table);
        if (($meta['tenant_column'] ?? null) === null) {
            throw new RuntimeException("Table {$table} has no tenant column; nothing was written.");
        }
        $mark = 'bp_written:' . $this->automationId . ':' . $inst . ':' . $fp;
        if (! Cache::add($mark, 1, 86400 * 30)) {
            return ['produced' => ['stored' => 0], 'public' => ['stored' => 0, 'already_stored' => true], 'summary' => 'This approved draft was already stored; it was not stored a second time.'];
        }
        $row = [$meta['tenant_column'] => $inst];
        foreach (['title' => $draft['title'], 'summary' => $draft['summary'], 'description' => $draft['summary'], 'content' => $draft['summary'], 'notes' => $draft['summary'], 'remarks' => $draft['summary']] as $col => $val) {
            if (in_array($col, $meta['columns'], true)) {
                $row[$col] = $val;
            }
        }
        if (count($row) < 2) {
            Cache::forget($mark);
            throw new RuntimeException("Table {$table} has no title/summary-type column to store the draft in. Nothing was written.");
        }
        foreach (['created_at', 'updated_at'] as $ts) {
            if (in_array($ts, $meta['columns'], true)) {
                $row[$ts] = now();
            }
        }
        try {
            $this->db->table($table)->insert($row);
        } catch (\Throwable $e) {
            Cache::forget($mark);
            throw $e;
        }

        return ['produced' => ['stored' => 1], 'public' => ['stored' => 1, 'table' => $table], 'summary' => "Stored the approved draft in {$table}."];
    }

    /** @return array{columns: array<int, string>, tenant_column: ?string} */
    private function tableMeta(string $table): array
    {
        foreach ((array) ($this->blueprint['tables'] ?? []) as $t) {
            if ($t['name'] === $table) {
                return ['columns' => $t['columns'], 'tenant_column' => $t['tenant_column']];
            }
        }
        $o = (array) ($this->blueprint['output_target'] ?? []);
        if (($o['table'] ?? null) === $table) {
            return ['columns' => $o['columns'], 'tenant_column' => $o['tenant_column']];
        }
        throw new RuntimeException("Table {$table} is not part of this automation's analysed tables.");
    }
}
