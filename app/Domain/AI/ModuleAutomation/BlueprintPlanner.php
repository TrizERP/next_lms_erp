<?php

namespace App\Domain\AI\ModuleAutomation;

/**
 * Turns a module analysis + the administrator's instruction into a PROPOSED agent workflow.
 *
 * Nothing is invented: every agent reads only tables the analysis found in the module's own code and schema; if the
 * module already has automation that covers the instruction, that automation is REUSED and no agent is generated for
 * the same work. The result is data (a blueprint). It is inert until validated, tested, approved and activated.
 */
final class BlueprintPlanner
{
    private const STOP = ['the', 'and', 'for', 'with', 'that', 'this', 'from', 'into', 'each', 'all', 'any', 'are', 'was', 'has', 'have', 'agents', 'agent', 'module', 'work', 'data', 'existing', 'actual', 'same', 'selected', 'automation', 'workflow', 'manual', 'process', 'read', 'produce', 'outputs', 'output', 'functionality', 'through', 'sequential'];
    /** An output table is only chosen when its own name says it holds generated drafts/reports. */
    private const OUTPUT_HINT = '/(report|summary|draft|insight|recommend|note|digest)/i';
    private const STATUS_HINT = '/^(status|state|stage|type|category|priority|result|grade|is_[a-z_]+)$/i';

    /**
     * @param  array<string, mixed>  $analysis  from ModuleAnalyzer::analyze()
     * @return array<string, mixed>
     */
    public function plan(array $analysis, string $instruction): array
    {
        $module = (string) $analysis['module'];
        $tokens = self::tokens($instruction);
        $existing = (array) ($analysis['existing_agents'] ?? []);

        $reused = [];
        foreach ($existing as $a) {
            $hay = strtolower(implode(' ', array_merge([(string) ($a['name'] ?? ''), (string) ($a['purpose'] ?? '')], (array) ($a['capabilities'] ?? []), (array) ($a['keywords'] ?? []), (array) ($a['produces'] ?? []))));
            $hay = str_replace('_', ' ', $hay);
            $hits = array_values(array_filter($tokens, static fn (string $t) => str_contains($hay, $t)));
            if ($hits !== []) {
                $reused[] = ['agent_key' => $a['agent_key'], 'name' => $a['name'] ?? $a['agent_key'], 'covers' => $hits, 'status' => 'existing'];
            }
        }

        $blueprint = [
            'version' => 1,
            'module' => $module,
            'instruction' => trim($instruction),
            'mode' => 'generate',
            'reused_agents' => $reused,
            'agents' => [],
            'output_target' => null,
            'notes' => [],
            'status' => 'proposed',
        ];

        if ($reused !== []) {
            $blueprint['mode'] = 'reuse_existing';
            $blueprint['notes'][] = 'The module already has automation that covers this request, so no new agent was generated for the same work.';

            return $blueprint;
        }

        $tables = (array) ($analysis['tables'] ?? []);
        $readable = array_values(array_filter($tables, static fn ($t) => $t['tenant_column'] !== null));
        if ($readable === []) {
            $blueprint['mode'] = 'blocked';
            $blueprint['notes'][] = $tables === []
                ? 'No table used by this module could be found in its code and schema, so there is nothing real to build an agent on.'
                : 'None of the module\'s tables carries a tenant column, so no agent can be restricted to one institute.';

            return $blueprint;
        }

        $target = null;
        foreach ($readable as $t) {
            if (in_array($t['access'], ['write', 'read_write'], true) && preg_match(self::OUTPUT_HINT, $t['name']) === 1) {
                $target = $t;
                break;
            }
        }
        $sources = array_values(array_filter($readable, static fn ($t) => $target === null || $t['name'] !== $target['name']));
        // The module's OWN tables (named after it) are what its automation reads; tables it only joins to (sections, divisions...)
        // belong to other modules and are not read by this module's agents.
        $own = array_values(array_filter($sources, static fn ($t) => str_contains($t['name'], str_replace('-', '_', $module))));
        if ($own !== []) {
            $sources = $own;
        }
        if ($sources === []) {
            $sources = $readable;
        }
        $sourceNames = array_map(static fn ($t) => $t['name'], $sources);

        // Focus columns: columns of the module's own tables that the instruction names, else its status-like columns.
        $focus = [];
        foreach ($sources as $t) {
            $named = array_values(array_filter($t['columns'], static fn ($c) => in_array(strtolower($c), $tokens, true) && $c !== ModuleAnalyzer::TENANT_COLUMN && $c !== 'id'));
            $status = array_values(array_filter($t['columns'], static fn ($c) => preg_match(self::STATUS_HINT, $c) === 1));
            $pick = $named !== [] ? $named[0] : ($status[0] ?? null);
            if ($pick !== null) {
                $focus[$t['name']] = $pick;
            }
        }

        $label = ucwords(str_replace(['_', '-'], ' ', $module));
        $agents = [];
        $agents[] = [
            'key' => "gen_{$module}_reader", 'role' => 'reader', 'name' => "{$label} Data Reader",
            'responsibility' => 'Reads this institute\'s records from the tables the ' . $label . ' screens already use: ' . implode(', ', $sourceNames) . '. Read-only.',
            'reads' => $sourceNames, 'writes' => [], 'requires' => [], 'produces' => ['tables', 'records'], 'depends_on' => [],
            'approval' => false, 'on_failure' => 'retry_then_ask',
        ];
        $agents[] = [
            'key' => "gen_{$module}_analyst", 'role' => 'analyst', 'name' => "{$label} Analyst",
            'responsibility' => 'Processes what the reader handed over: counts, missing values and a breakdown by ' . ($focus === [] ? 'record volume' : implode(', ', array_unique(array_values($focus)))) . ', to answer: "' . trim($instruction) . '".',
            'reads' => [], 'writes' => [], 'requires' => ['tables', 'records'], 'produces' => ['findings'], 'depends_on' => ["gen_{$module}_reader"],
            'approval' => false, 'on_failure' => 'retry_then_ask', 'focus' => $focus,
        ];
        $agents[] = [
            'key' => "gen_{$module}_drafter", 'role' => 'drafter', 'name' => "{$label} Report Drafter",
            'responsibility' => 'Writes the draft report from the analyst\'s findings. It is a draft: nothing is stored in the module until an administrator approves it.',
            'reads' => [], 'writes' => [], 'requires' => ['findings'], 'produces' => ['draft', 'fingerprint'], 'depends_on' => ["gen_{$module}_analyst"],
            'approval' => false, 'on_failure' => 'retry_then_ask',
        ];
        if ($target !== null) {
            $agents[] = [
                'key' => "gen_{$module}_approval", 'role' => 'approval', 'name' => "{$label} Draft Approval",
                'responsibility' => 'Stops the cycle until an administrator approves exactly this draft before it is stored in ' . $target['name'] . '.',
                'reads' => [], 'writes' => [], 'requires' => ['draft', 'fingerprint'], 'produces' => ['approved_draft', 'fingerprint'], 'depends_on' => ["gen_{$module}_drafter"],
                'approval' => true, 'on_failure' => 'ask_user',
            ];
            $agents[] = [
                'key' => "gen_{$module}_writer", 'role' => 'writer', 'name' => "{$label} Output Writer",
                'responsibility' => 'Stores the approved draft in ' . $target['name'] . ' for this institute, once; the same draft is never stored twice.',
                'reads' => [], 'writes' => [$target['name']], 'requires' => ['approved_draft', 'fingerprint'], 'produces' => ['stored'], 'depends_on' => ["gen_{$module}_approval"],
                'approval' => false, 'on_failure' => 'ask_user',
            ];
            $blueprint['output_target'] = ['table' => $target['name'], 'columns' => $target['columns'], 'tenant_column' => $target['tenant_column']];
        } else {
            $blueprint['notes'][] = 'No report/draft table was found in this module, so the result stays a draft in the run history; nothing is written to the module.';
        }

        $blueprint['agents'] = array_map(static fn (array $a) => $a + ['status' => 'proposed'], $agents);
        $blueprint['tables'] = array_map(static fn ($t) => ['name' => $t['name'], 'columns' => $t['columns'], 'tenant_column' => $t['tenant_column'], 'access' => $t['access']], $readable);
        $blueprint['evidence'] = ['controllers' => $analysis['controllers'] ?? [], 'routes_found' => $analysis['routes_found'] ?? 0, 'unresolved_tables' => $analysis['unresolved_tables'] ?? []];

        return $blueprint;
    }

    /** @return array<int, string> */
    public static function tokens(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $w) => strlen($w) >= 3 && ! in_array($w, self::STOP, true))));
    }
}
