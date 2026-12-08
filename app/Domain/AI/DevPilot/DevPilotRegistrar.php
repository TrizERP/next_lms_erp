<?php

namespace App\Domain\AI\DevPilot;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Registers the Autonomous Development agents (DevPilotCatalog) in the existing `ai_agents` table. Idempotent. `plan()` only reads; `apply()` is the only
 * write, and it is reached only from the artisan command with an explicit `--apply`.
 */
class DevPilotRegistrar
{
    private const JSON = ['allowed_tools', 'allowed_entities', 'allowed_signal_keys', 'allowed_roles', 'config', 'input_schema', 'output_schema'];

    /**
     * @return array<int, array{agent_key: string, action: string}>  action: create | update | unchanged
     */
    public function plan(?int $subInstituteId): array
    {
        $this->assertTable();
        $out = [];
        foreach (DevPilotCatalog::definitions() as $def) {
            $existing = $this->existing($def['agent_key'], $subInstituteId);
            $out[] = ['agent_key' => $def['agent_key'], 'action' => $existing === null ? 'create' : ($this->differs($existing, $def) ? 'update' : 'unchanged')];
        }

        return $out;
    }

    /** @return array<int, array{agent_key: string, action: string}> */
    public function apply(?int $subInstituteId): array
    {
        $plan = $this->plan($subInstituteId);
        $defs = array_column(DevPilotCatalog::definitions(), null, 'agent_key');

        foreach ($plan as $item) {
            if ($item['action'] === 'unchanged') {
                continue;
            }
            $row = $this->row($defs[$item['agent_key']]);
            if ($item['action'] === 'create') {
                DB::table('ai_agents')->insert($row + ['sub_institute_id' => $subInstituteId, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $this->query($item['agent_key'], $subInstituteId)->update($row + ['updated_at' => now()]);
            }
        }

        return $plan;
    }

    private function assertTable(): void
    {
        if (! Schema::hasTable('ai_agents')) {
            throw new RuntimeException('The ai_agents table does not exist in this database.');
        }
    }

    private function query(string $key, ?int $subInstituteId)
    {
        $q = DB::table('ai_agents')->where('agent_key', $key);

        return $subInstituteId === null ? $q->whereNull('sub_institute_id') : $q->where('sub_institute_id', $subInstituteId);
    }

    private function existing(string $key, ?int $subInstituteId): ?object
    {
        return $this->query($key, $subInstituteId)->first();
    }

    /** @param array<string, mixed> $def @return array<string, mixed> */
    private function row(array $def): array
    {
        $row = $def;
        foreach (self::JSON as $col) {
            $row[$col] = json_encode($def[$col]);
        }

        return $row;
    }

    /** @param array<string, mixed> $def */
    private function differs(object $existing, array $def): bool
    {
        foreach ($this->row($def) as $col => $value) {
            $current = $existing->{$col} ?? null;
            if (in_array($col, self::JSON, true)) {
                if (json_decode((string) $current, true) !== $def[$col]) {
                    return true;
                }
            } elseif ((string) $current !== (string) (is_bool($value) ? (int) $value : $value)) {
                return true;
            }
        }

        return false;
    }
}
