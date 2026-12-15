<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\PipelineStageLedger;
use App\Domain\AI\Orchestration\PipelineStageRunner;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;
use PDO;
use Throwable;

/**
 * Proves a proposed blueprint works BEFORE it is allowed near real data.
 *
 * It builds a throwaway in-memory SQLite database whose tables have exactly the columns the module analysis found,
 * fills it with disposable rows for two fictitious institutes, and drives the blueprint through the SAME
 * PipelineStageRunner the orchestrator uses (array cache, in-memory ledger). The shared database is never opened:
 * the only connection used is a private PDO(sqlite::memory:) created here.
 */
final class BlueprintSandboxTester
{
    private const STORE = 'modauto_sandbox';
    private const INST_A = 900001;
    private const INST_B = 900002;
    private const INST_EMPTY = 900003;

    /** @param array<string, mixed> $bp @return array{passed: bool, scenarios: array<int, array<string, mixed>>, isolation: string} */
    public function test(array $bp, int $userId = 1): array
    {
        // A cache store of its own (array driver, one process): it can be flushed freely and shares nothing with the real caches.
        $prev = config('cache.default');
        config(['cache.stores.' . self::STORE => ['driver' => 'array', 'serialize' => false], 'cache.default' => self::STORE]);
        Cache::forgetDriver(self::STORE);
        try {
            return $this->runAll($bp, $userId);
        } finally {
            Cache::forgetDriver(self::STORE);
            config(['cache.default' => $prev]);
        }
    }

    /** @param array<string, mixed> $bp */
    private function runAll(array $bp, int $userId): array
    {
        $agents = array_values((array) $bp['agents']);
        $count = count($agents);
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->fixture($db, $bp);

        $scenarios = [];
        $record = static function (string $name, bool $ok, string $detail) use (&$scenarios): void {
            $scenarios[] = ['scenario' => $name, 'passed' => $ok, 'detail' => $detail];
        };

        $executions = [];
        $failOnce = null;
        $approved = [];
        $mk = function () use ($bp, $db, &$approved, &$executions, &$failOnce): BlueprintStageEngine {
            return new BlueprintStageEngine($bp, $db, static fn (string $fp): bool => isset($approved[$fp]), function (int $n, string $role) use (&$executions, &$failOnce): void {
                $executions[$n] = ($executions[$n] ?? 0) + 1;
                if ($failOnce !== null && $failOnce === $n) {
                    $failOnce = null;
                    throw new \RuntimeException('Simulated provider timeout: request timed out');
                }
            }, 'sandbox');
        };
        $ledgerStore = [];
        $runner = new PipelineStageRunner(
            new PipelineStageLedger(
                static function (int $i, string $r, string $a) use (&$ledgerStore): ?array { return $ledgerStore[$i . '|' . $r . '|' . $a] ?? null; },
                static function (int $i, string $r, string $a, array $l) use (&$ledgerStore): void { $ledgerStore[$i . '|' . $r . '|' . $a] = $l; }
            ),
        );
        $defs = [];
        foreach ($agents as $i => $a) {
            $defs[$i + 1] = ['name' => $a['name']] + (! empty($a['approval']) ? ['approval' => ['what' => 'Storing the draft report', 'after' => 'The draft is stored once.', 'approve_via' => 'module_automation']] : []);
        }
        $scope = static fn (int $inst) => new McpRequestContext($userId, 'admin', $inst, [$inst], null, null, null, null, true, false);
        $drive = fn (int $inst, string $ref) => $runner->run('gen:' . $bp['module'], 'Generated automation', $mk(), $scope($inst), [], $ref, $count, $defs);
        $stages = static fn (array $r): array => (array) ($r['result']['_orchestration']['stages'] ?? []);
        $target = $bp['output_target']['table'] ?? null;

        // 1. Sequence, hand-offs and (when present) the approval gate.
        $r1 = $drive(self::INST_A, 'sbx-1');
        $st = $stages($r1);
        $hasGate = count(array_filter($agents, static fn ($a) => ! empty($a['approval']))) > 0;
        $expectStatus = $hasGate ? 'awaiting_approval' : 'completed';
        $order = array_map(static fn ($s) => $s['agent_name'], array_filter($st, static fn ($s) => in_array($s['status'], ['completed', 'awaiting_approval'], true)));
        $record('sequence_and_handoffs', $r1['status'] === $expectStatus && array_values($order) === array_column($agents, 'name'),
            sprintf('status=%s (expected %s); agents ran in order: %s', $r1['status'], $expectStatus, implode(' > ', $order)));
        $record('handoff_recorded_between_agents', count(array_filter($st, static fn ($s) => ! empty($s['handoff']))) >= max(0, $count - 1),
            'Each finished agent recorded who it handed over to.');
        $record('no_write_before_approval', $target === null || (int) $db->table($target)->count() === 0, $target === null ? 'No output table.' : "{$target} is still empty while the draft awaits approval.");

        // 2. Approval then the single write; a re-run does not store it twice.
        if ($hasGate) {
            $fp = (string) ($r1['result']['_orchestration']['approval']['payload_fingerprint'] ?? '');
            $approved[$fp] = true;
            $r2 = $drive(self::INST_A, 'sbx-1');
            $rows = (int) $db->table($target)->where($bp['output_target']['tenant_column'], self::INST_A)->count();
            $other = (int) $db->table($target)->where($bp['output_target']['tenant_column'], '!=', self::INST_A)->count();
            $record('approved_draft_is_stored_once', $r2['status'] === 'completed' && $rows === 1 && $other === 0, sprintf('status=%s; rows for the institute=%d; rows for any other institute=%d', $r2['status'], $rows, $other));
            $drive(self::INST_A, 'sbx-1b');
            $rowsAfter = (int) $db->table($target)->count();
            $record('duplicate_write_prevented', $rowsAfter === 1, "After running the same approved draft again the table still holds {$rowsAfter} row(s).");
        }

        // 3. Tenant isolation: the reader's own output holds only the institute's rows, and the count matches what that institute owns.
        $readTables = (array) $agents[0]['reads'];
        $expected = 0;
        foreach ($readTables as $t) {
            $expected += (int) $db->table($t)->where('sub_institute_id', self::INST_A)->count();
        }
        $probe = $mk();
        $p = $probe->runStep(self::INST_A, $scope(self::INST_A), 1);
        $state = Cache::get($probe->stateKey(self::INST_A, (string) ($p['run_id'] ?? '')));
        $foreign = 0;
        $seen = 0;
        foreach ((array) ($state['outputs'][1]['records'] ?? []) as $rows) {
            foreach ($rows as $row) {
                $seen++;
                $foreign += (int) ((int) ($row['sub_institute_id'] ?? -1) !== self::INST_A);
            }
        }
        $record('tenant_isolation', $expected > 0 && $seen === $expected && $foreign === 0, sprintf('The reader returned %d record(s), all institute A\'s (A owns %d); %d record(s) belonged to another institute.', $seen, $expected, $foreign));

        // 4. A failure stops the cycle at that agent, and resume repeats nothing that finished.
        $executions = [];
        $failOnce = min(2, $count);
        $rf = $drive(self::INST_A, 'sbx-2');
        $stf = $stages($rf);
        $failedAt = null;
        foreach ($stf as $s) {
            if ($s['status'] === 'failed') {
                $failedAt = $s['step'];
            }
        }
        $record('failure_stops_downstream', $rf['status'] === 'failed' && $failedAt === min(2, $count) && count(array_filter($stf, static fn ($s) => $s['status'] === 'completed')) === $failedAt - 1,
            sprintf('status=%s; stopped at agent %s with a diagnosed cause: %s', $rf['status'], (string) $failedAt, (string) ($stf[$failedAt - 1]['diagnosis']['cause'] ?? 'none')));
        Cache::store(self::STORE)->flush();   // the saved run state is lost: resume must come from the checkpoint
        $before = $executions;
        $rr = $drive(self::INST_A, 'sbx-2');
        $okStatus = 'completed';   // the draft was approved in step 2 and its fingerprint is unchanged
        $repeated = [];
        foreach ($before as $n => $c) {
            if ($n < $failedAt && ($executions[$n] ?? 0) > $c) {
                $repeated[] = $n;
            }
        }
        $record('resume_from_checkpoint_without_repeating', $rr['status'] === $okStatus && $repeated === [] && ($executions[1] ?? 0) === 1,
            sprintf('after resume status=%s; agents re-executed that had already finished: %s; %s', $rr['status'], $repeated === [] ? 'none' : implode(',', $repeated), implode(' ', (array) ($rr['result']['_orchestration']['notes'] ?? []))));

        // 5. No data for an institute is reported as such and nothing downstream runs.
        $re = $drive(self::INST_EMPTY, 'sbx-3');
        $record('missing_data_is_diagnosed', $re['status'] === 'failed' && (($stages($re)[0]['diagnosis']['cause'] ?? '') === 'no_data' || ($stages($re)[0]['status'] ?? '') === 'failed'),
            sprintf('status=%s; %s', $re['status'], (string) ($re['error'] ?? '')));

        $passed = count(array_filter($scenarios, static fn ($s) => ! $s['passed'])) === 0;

        return ['passed' => $passed, 'scenarios' => $scenarios, 'isolation' => 'A private in-memory SQLite database and an array cache were used. The shared database was not opened and no real record was read or written.'];
    }

    /** @param array<string, mixed> $bp */
    private function fixture(SQLiteConnection $db, array $bp): void
    {
        $tables = (array) $bp['tables'];
        $statusLike = [];
        foreach ((array) ($bp['agents'][1]['focus'] ?? []) as $t => $c) {
            $statusLike[$t] = $c;
        }
        foreach ($tables as $t) {
            $defs = [];
            foreach ($t['columns'] as $c) {
                $defs[] = $c === 'id' ? '"id" INTEGER PRIMARY KEY AUTOINCREMENT' : '"' . str_replace('"', '', $c) . '" ' . ($c === $t['tenant_column'] ? 'INTEGER' : 'TEXT');
            }
            $db->statement('CREATE TABLE "' . str_replace('"', '', $t['name']) . '" (' . implode(', ', $defs) . ')');
            if (($bp['output_target']['table'] ?? null) === $t['name']) {
                continue;   // the output table starts empty
            }
            foreach ([self::INST_A => 6, self::INST_B => 4] as $inst => $n) {
                for ($i = 1; $i <= $n; $i++) {
                    $row = [];
                    foreach ($t['columns'] as $c) {
                        if ($c === 'id') {
                            continue;
                        }
                        $row[$c] = $c === $t['tenant_column'] ? $inst : (($statusLike[$t['name']] ?? null) === $c ? ($i % 2 ? 'open' : 'closed') : ($i === 3 ? null : 'v' . $i));
                    }
                    $db->table($t['name'])->insert($row);
                }
            }
        }
    }
}
