<?php

namespace App\Domain\AI\ModuleAutomation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Where a proposed automation lives until an administrator approves it, and where an approved one is registered.
 *
 *  - Proposals are cache entries (7 days). They are not agents: nothing is registered, shown as active or runnable.
 *  - Activation writes ONE manifest row per agent into the existing `ai_agents` table, scoped to the institute, so the
 *    Central Agent Registry discovers them exactly as it discovers every other agent. No migration, no new table.
 *  - The full blueprint is kept in the first row's `config`; the rows are the single source the orchestrator reads.
 */
final class GeneratedAutomationStore
{
    public const RUNNER = GeneratedAgent::class;
    private const TTL = 604800;

    /** @param array<string, mixed> $record */
    private function put(int $inst, string $id, array $record): array
    {
        Cache::put($this->k($inst, $id), $record, self::TTL);

        return $record;
    }

    private function k(int $inst, string $id): string
    {
        return 'modauto:proposal:' . $inst . ':' . $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $inst, string $id): ?array
    {
        $r = Cache::get($this->k($inst, $id));

        if (is_array($r) && (int) ($r['sub_institute_id'] ?? 0) === $inst) {
            return $r;
        }

        foreach ($this->active($inst) as $bp) {
            $pid = (string) ($bp['proposal'] ?? '');
            if ($pid === '') {
                $pid = 'ACTIVE-' . strtoupper(substr(md5((string) ($bp['module'] ?? '')), 0, 8));
            }
            if ($pid === $id) {
                return $this->reconstructActiveProposal($inst, $bp, $pid);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $blueprint @param array<string, mixed> $validation @return array<string, mixed> */
    public function propose(int $inst, int $userId, array $blueprint, array $validation, array $analysisSummary): array
    {
        $id = 'MA-' . strtoupper(Str::random(10));
        $index = (array) Cache::get('modauto:index:' . $inst, []);
        $index[] = $id;
        Cache::put('modauto:index:' . $inst, array_slice(array_values(array_unique($index)), -50), self::TTL);

        return $this->put($inst, $id, [
            'id' => $id, 'sub_institute_id' => $inst, 'created_by' => $userId, 'created_at' => now()->toIso8601String(),
            'module' => $blueprint['module'], 'status' => $validation['valid'] ? 'proposed' : 'rejected',
            'blueprint' => $blueprint, 'validation' => $validation, 'analysis' => $analysisSummary, 'test' => null, 'approved_by' => null, 'activated_at' => null,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function proposals(int $inst): array
    {
        $out = [];
        $seenIds = [];
        $activeModules = [];
        foreach (array_reverse((array) Cache::get('modauto:index:' . $inst, [])) as $id) {
            if ($r = $this->find($inst, (string) $id)) {
                $out[] = $r;
                $seenIds[(string) ($r['id'] ?? $id)] = true;
                if (($r['status'] ?? '') === 'active' && ! empty($r['module'])) {
                    $activeModules[(string) $r['module']] = true;
                }
            }
        }

        foreach ($this->active($inst) as $bp) {
            $mod = (string) ($bp['module'] ?? '');
            $pid = (string) ($bp['proposal'] ?? '');
            if ($pid === '') {
                $pid = 'ACTIVE-' . strtoupper(substr(md5($mod), 0, 8));
            }
            if (isset($seenIds[$pid]) || ($mod !== '' && isset($activeModules[$mod]))) {
                continue;
            }
            $seenIds[$pid] = true;
            if ($mod !== '') {
                $activeModules[$mod] = true;
            }
            $out[] = $this->reconstructActiveProposal($inst, $bp, $pid);
        }

        return $out;
    }

    /** @param array<string, mixed> $bp @return array<string, mixed> */
    private function reconstructActiveProposal(int $inst, array $bp, string $id): array
    {
        $tables = array_map(fn ($t) => [
            'name' => (string) ($t['name'] ?? ''),
            'access' => 'read',
            'tenant_column' => $t['tenant_column'] ?? null,
        ], (array) ($bp['tables'] ?? []));

        return [
            'id' => $id,
            'sub_institute_id' => $inst,
            'created_by' => 0,
            'created_at' => now()->toIso8601String(),
            'module' => (string) ($bp['module'] ?? ''),
            'status' => 'active',
            'blueprint' => $bp,
            'validation' => ['valid' => true, 'errors' => [], 'checks' => []],
            'analysis' => [
                'routes_found' => 0,
                'controllers' => [],
                'tenant_isolated' => true,
                'unresolved_tables' => [],
                'tables' => $tables,
                'manual_workflow' => ['views' => 0, 'mutations' => 0],
                'existing_agents' => [],
            ],
            'test' => null,
            'approved_by' => null,
            'activated_at' => null,
        ];
    }

    /** @param array<string, mixed> $test @return array<string, mixed> */
    public function recordTest(int $inst, string $id, array $test): array
    {
        $r = $this->mustFind($inst, $id);
        $r['test'] = $test + ['tested_at' => now()->toIso8601String()];
        if ($r['status'] === 'proposed' && $test['passed']) {
            $r['status'] = 'tested';
        }

        return $this->put($inst, $id, $r);
    }

    /** @return array<string, mixed> */
    public function approve(int $inst, string $id, int $userId): array
    {
        $r = $this->mustFind($inst, $id);
        if (! ($r['validation']['valid'] ?? false)) {
            throw new RuntimeException('This proposal did not pass validation and cannot be approved.');
        }
        if (($r['test']['passed'] ?? false) !== true) {
            throw new RuntimeException('This proposal has not passed its isolated test run. Run the test first; approval is only possible after it passes.');
        }
        $r['status'] = 'approved';
        $r['approved_by'] = $userId;

        return $this->put($inst, $id, $r);
    }

    /**
     * Register the approved agents in `ai_agents`. Refuses unless the proposal is approved, and never overwrites an
     * existing agent: a key that is already registered for the institute stops the activation.
     *
     * @return array<string, mixed>
     */
    public function activate(int $inst, string $id, int $userId): array
    {
        $r = $this->mustFind($inst, $id);
        if ($r['status'] !== 'approved') {
            throw new RuntimeException('Only an approved, tested proposal can be activated.');
        }
        if (! Schema::hasTable('ai_agents')) {
            throw new RuntimeException('The agent registry table is not available.');
        }
        $bp = (array) $r['blueprint'];
        if ($this->activeBlueprint($inst, (string) $bp['module']) !== null) {
            throw new RuntimeException('This module already has an active generated automation for this institute.');
        }
        $keys = array_map(static fn ($a) => (string) $a['key'], (array) $bp['agents']);
        $taken = DB::table('ai_agents')->whereIn('agent_key', $keys)->where(fn ($q) => $q->where('sub_institute_id', $inst)->orWhereNull('sub_institute_id'))->pluck('agent_key')->all();
        if ($taken !== []) {
            throw new RuntimeException('Already registered, not duplicated: ' . implode(', ', $taken));
        }

        DB::transaction(function () use ($bp, $inst, $id): void {
            foreach (array_values((array) $bp['agents']) as $i => $a) {
                DB::table('ai_agents')->insert([
                    'agent_key' => $a['key'], 'name' => $a['name'], 'domain' => 'k12', 'purpose' => $a['responsibility'], 'description' => 'Generated from the ' . $bp['module'] . ' module analysis (' . $id . ').',
                    'runner_class' => self::RUNNER, 'agent_type' => 'domain',
                    'allowed_tools' => json_encode([]), 'allowed_entities' => json_encode([]), 'allowed_signal_keys' => json_encode([]),
                    'max_verb' => 'recommend', 'may_execute_actions' => 0,
                    'allowed_roles' => json_encode(['admin']), 'timeout_seconds' => 120, 'max_retries' => 1,
                    'config' => json_encode(['generated' => true, 'proposal' => $id, 'module' => $bp['module'], 'stage' => $i + 1, 'role' => $a['role']] + ($i === 0 ? ['blueprint' => $bp] : [])),
                    'status' => 1, 'sub_institute_id' => $inst, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $r['status'] = 'active';
        $r['activated_at'] = now()->toIso8601String();
        $r['activated_by'] = $userId;
        $this->put($inst, $id, $r);

        return $r;
    }

    /** @return array<string, mixed>|null the blueprint of this institute's active generated automation for a module */
    public function activeBlueprint(int $inst, string $module): ?array
    {
        foreach ($this->active($inst) as $bp) {
            if ($bp['module'] === $module) {
                return $bp;
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> every active generated automation of the institute (blueprints, status active) */
    public function active(int $inst): array
    {
        try {
            if (! Schema::hasTable('ai_agents')) {
                return [];
            }
            $rows = DB::table('ai_agents')->where('runner_class', self::RUNNER)->where('sub_institute_id', $inst)->where('status', 1)->orderBy('id')->get(['config']);
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $cfg = json_decode((string) $row->config, true);
            if (is_array($cfg) && is_array($cfg['blueprint'] ?? null)) {
                $bp = $cfg['blueprint'];
                $bp['status'] = 'active';
                $bp['proposal'] = $cfg['proposal'] ?? null;
                $out[] = $bp;
            }
        }

        return $out;
    }

    /** An administrator approved exactly this draft (by fingerprint). */
    public function approveDraft(int $inst, string $module, string $fingerprint, int $userId): void
    {
        if (preg_match('/^[a-f0-9]{40}$/', $fingerprint) !== 1) {
            throw new RuntimeException('That is not a valid draft reference.');
        }
        Cache::put(self::approvalKey($inst, $module, $fingerprint), ['by' => $userId, 'at' => now()->toIso8601String()], self::TTL);
    }

    public function isDraftApproved(int $inst, string $module, string $fingerprint): bool
    {
        return Cache::has(self::approvalKey($inst, $module, $fingerprint));
    }

    private static function approvalKey(int $inst, string $module, string $fp): string
    {
        return 'modauto:draft_approved:' . $inst . ':' . $module . ':' . $fp;
    }

    /** @return array<string, mixed> */
    private function mustFind(int $inst, string $id): array
    {
        return $this->find($inst, $id) ?? throw new RuntimeException('No such proposal for your institute (it may have expired).');
    }
}
