<?php

namespace App\Domain\AI\ModuleAutomation;

/**
 * Static checks on a proposed blueprint, before anything runs: a real dependency chain, every agent's input produced
 * by an earlier agent, no duplicate of an existing agent, tenant-scoped tables only, and a human approval before any
 * write. Returns every problem found, not only the first.
 */
final class BlueprintValidator
{
    /** @param array<string, mixed> $bp @param array<int, string> $existingKeys keys already in the registry @return array{valid: bool, errors: array<int, string>, checks: array<int, array{check: string, passed: bool, detail: string}>} */
    public function validate(array $bp, array $existingKeys = []): array
    {
        $errors = [];
        $checks = [];
        $add = static function (string $check, bool $ok, string $detail) use (&$errors, &$checks): void {
            $checks[] = ['check' => $check, 'passed' => $ok, 'detail' => $detail];
            if (! $ok) {
                $errors[] = $check . ': ' . $detail;
            }
        };

        $agents = array_values((array) ($bp['agents'] ?? []));
        $add('has_agents', $agents !== [] && ($bp['mode'] ?? '') === 'generate', $agents === [] ? 'No agent is proposed (mode: ' . ($bp['mode'] ?? '?') . ').' : count($agents) . ' agent(s) proposed.');
        if ($agents === []) {
            return ['valid' => false, 'errors' => $errors, 'checks' => $checks];
        }

        $keys = array_map(static fn ($a) => (string) $a['key'], $agents);
        $dups = array_diff_assoc($keys, array_unique($keys));
        $add('unique_keys', $dups === [], $dups === [] ? 'Every agent key is unique.' : 'Duplicate keys: ' . implode(', ', array_unique($dups)));
        $clash = array_values(array_intersect($keys, $existingKeys));
        $add('no_duplicate_of_existing', $clash === [], $clash === [] ? 'No proposed agent duplicates a registered one.' : 'Already registered: ' . implode(', ', $clash));

        // Dependencies: only on earlier agents, so the order is a real chain and cannot loop.
        $seen = [];
        $bad = [];
        $produced = [];
        $inputBad = [];
        foreach ($agents as $a) {
            foreach ((array) $a['depends_on'] as $d) {
                if (! in_array($d, $seen, true)) {
                    $bad[] = "{$a['key']} depends on {$d}";
                }
            }
            foreach ((array) $a['requires'] as $need) {
                if (! in_array($need, $produced, true)) {
                    $inputBad[] = "{$a['key']} needs '{$need}' which no earlier agent produces";
                }
            }
            $seen[] = $a['key'];
            $produced = array_merge($produced, (array) $a['produces']);
        }
        $add('dependencies_ordered', $bad === [], $bad === [] ? 'Every dependency is an earlier agent.' : implode('; ', $bad));
        $add('handoffs_satisfied', $inputBad === [], $inputBad === [] ? 'Every agent\'s input is produced by an earlier agent.' : implode('; ', $inputBad));

        $tables = [];
        foreach ((array) ($bp['tables'] ?? []) as $t) {
            $tables[$t['name']] = $t;
        }
        $noTenant = [];
        $unknown = [];
        foreach ($agents as $a) {
            foreach (array_merge((array) $a['reads'], (array) $a['writes']) as $t) {
                if (! isset($tables[$t]) && ($bp['output_target']['table'] ?? null) !== $t) {
                    $unknown[] = $t;
                } elseif (($tables[$t]['tenant_column'] ?? ($bp['output_target']['tenant_column'] ?? null)) === null) {
                    $noTenant[] = $t;
                }
            }
        }
        $add('tables_are_analysed', $unknown === [], $unknown === [] ? 'Every table an agent touches was found by the module analysis.' : 'Not found by the analysis: ' . implode(', ', array_unique($unknown)));
        $add('tenant_isolated', $noTenant === [], $noTenant === [] ? 'Every table has a tenant column, so each agent is limited to one institute.' : 'No tenant column: ' . implode(', ', array_unique($noTenant)));

        $writeIdx = null;
        $approvalIdx = null;
        foreach ($agents as $i => $a) {
            if (! empty($a['writes']) && $writeIdx === null) {
                $writeIdx = $i;
            }
            if (! empty($a['approval']) && $approvalIdx === null) {
                $approvalIdx = $i;
            }
        }
        $add('write_requires_approval', $writeIdx === null || ($approvalIdx !== null && $approvalIdx < $writeIdx),
            $writeIdx === null ? 'No agent writes to the module.' : ($approvalIdx !== null && $approvalIdx < $writeIdx ? 'An administrator approval comes before the first write.' : 'A write is proposed with no approval before it.'));
        $add('failure_behaviour_defined', count(array_filter($agents, static fn ($a) => empty($a['on_failure']))) === 0, 'Every agent states what happens when it fails.');

        return ['valid' => $errors === [], 'errors' => $errors, 'checks' => $checks];
    }
}
