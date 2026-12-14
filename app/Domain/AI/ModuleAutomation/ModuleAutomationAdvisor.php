<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\DevPilot\Model\DevModel;
use App\Services\Mcp\McpRequestContext;

/**
 * Before anything is proposed: how does this module work today, on which data, and what could an automation do about it?
 *
 * The facts (screens, tables, columns, read or write) come from ModuleAnalyzer and are never invented. The language model is
 * only asked to describe the manual work in plain words and to write a few ready-to-use instructions from those facts. If it
 * is unavailable or answers badly, the suggestions are built from the same facts by rule, and the reply says so (`ai_used`).
 * Nothing is stored and nothing is written.
 */
final class ModuleAutomationAdvisor
{
    private const STATUS_HINT = '/status|state|stage|approved|pending|due|paid|balance|result|grade/i';

    public function __construct(private readonly ?DevModel $model = null)
    {
    }

    /**
     * @param  array<string, mixed>  $analysis  ModuleAnalyzer::analyze()
     * @return array<string, mixed>
     */
    public function advise(McpRequestContext $scope, array $analysis): array
    {
        $facts = $this->facts($analysis);
        $ai = $this->ask($scope, $facts);

        $summary = $ai['summary'] ?? $this->ruleSummary($facts);
        $steps = $ai['manual_steps'] ?? $this->ruleSteps($analysis);
        $suggestions = $ai['suggestions'] ?? $this->ruleSuggestions($facts);

        return [
            'module' => $facts['module'],
            'ai_used' => $ai !== null,
            'summary' => $summary,
            'screens' => ['routes' => $facts['routes'], 'views' => $facts['views'], 'changes' => $facts['changes'], 'controllers' => $facts['controllers'], 'sample' => $facts['endpoints']],
            'data' => $facts['tables'],
            'manual_steps' => $steps,
            'suggestions' => $suggestions,
            'tenant_isolated' => (bool) ($analysis['tenant_isolated'] ?? false),
            'unresolved_tables' => array_values($analysis['unresolved_tables'] ?? []),
            'existing_agents' => array_values(array_map(static fn ($a) => ['agent_key' => $a['agent_key'] ?? '', 'name' => $a['name'] ?? '', 'purpose' => $a['purpose'] ?? ''], $analysis['existing_agents'] ?? [])),
            'buildable' => $facts['tables'] !== [],
            'note' => $facts['tables'] === [] ? 'No table used by this module could be found in its code and schema, so there is nothing real to build an automation on yet.' : null,
        ];
    }

    /** @return array<string, mixed> */
    private function facts(array $a): array
    {
        $tables = [];
        foreach ($a['tables'] ?? [] as $t) {
            $tables[] = [
                'name' => (string) $t['name'],
                'columns' => array_slice(array_map('strval', $t['columns'] ?? []), 0, 25),
                'access' => (string) ($t['access'] ?? 'read'),
                'tenant_column' => $t['tenant_column'] ?? null,
            ];
        }

        return [
            'module' => (string) ($a['module'] ?? ''),
            'routes' => (int) ($a['routes_found'] ?? 0),
            'views' => (int) ($a['manual_workflow']['views'] ?? 0),
            'changes' => (int) ($a['manual_workflow']['mutations'] ?? 0),
            'controllers' => array_map(static fn ($c) => class_basename((string) $c), $a['controllers'] ?? []),
            'endpoints' => array_slice(array_map(static fn ($e) => ['method' => (string) $e['method'], 'uri' => (string) $e['uri']], $a['manual_workflow']['endpoints'] ?? []), 0, 25),
            'tables' => $tables,
        ];
    }

    /** @return array<string, mixed>|null */
    private function ask(McpRequestContext $scope, array $facts): ?array
    {
        if ($this->model === null || $facts['tables'] === []) {
            return null;
        }
        $system = 'You help school administrators automate manual work. You are given FACTS about one module of a school ERP: its screens (routes) and the database tables and columns its code reads or writes. '
            . 'Use only these facts. Never invent a table, column or screen. Write plain language a school administrator understands. Reply with JSON only: '
            . '{"summary": "2-3 sentences: what staff do manually in this module and on which data", "manual_steps": ["4-7 short steps of the manual work, in order"], '
            . '"suggestions": [{"title": "short title", "why": "one sentence on the benefit", "prompt": "a ready-to-use instruction of 1-3 sentences telling automation agents what to read, analyse and draft, naming real tables"}]} '
            . 'Give exactly 3 suggestions. The automation agents only READ tables, analyse them and draft a report for a person to approve.';
        $raw = $this->model->json($scope, $system, json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', 1500);

        return is_array($raw) ? $this->clean($raw, $facts) : null;
    }

    /** @return array<string, mixed>|null */
    private function clean(array $raw, array $facts): ?array
    {
        $summary = is_string($raw['summary'] ?? null) ? trim($raw['summary']) : '';
        $steps = array_values(array_filter(array_map(static fn ($s) => is_string($s) ? mb_substr(trim($s), 0, 240) : '', is_array($raw['manual_steps'] ?? null) ? $raw['manual_steps'] : [])));
        $suggestions = [];
        foreach (is_array($raw['suggestions'] ?? null) ? $raw['suggestions'] : [] as $s) {
            $prompt = is_array($s) && is_string($s['prompt'] ?? null) ? trim($s['prompt']) : '';
            if (mb_strlen($prompt) < 10) {
                continue;
            }
            $suggestions[] = ['title' => mb_substr(trim((string) ($s['title'] ?? 'Suggestion')), 0, 80), 'why' => mb_substr(trim((string) ($s['why'] ?? '')), 0, 240), 'prompt' => mb_substr($prompt, 0, 600)];
        }
        if ($summary === '' || $steps === [] || $suggestions === []) {
            return null;
        }

        return ['summary' => mb_substr($summary, 0, 600), 'manual_steps' => array_slice($steps, 0, 8), 'suggestions' => array_slice($suggestions, 0, 3)];
    }

    private function ruleSummary(array $f): string
    {
        if ($f['tables'] === []) {
            return "The code of {$f['module']} was found ({$f['routes']} screens/routes) but no table it uses could be resolved.";
        }
        $names = implode(', ', array_map(static fn ($t) => $t['name'], array_slice($f['tables'], 0, 6)));

        return "Staff use {$f['views']} view screen(s) and {$f['changes']} action(s) in this module, working on the tables: {$names}.";
    }

    /** @return array<int, string> */
    private function ruleSteps(array $a): array
    {
        $steps = [];
        foreach ($a['manual_workflow']['endpoints'] ?? [] as $e) {
            $uri = trim((string) $e['uri'], '/');
            $verb = in_array(strtoupper((string) $e['method']), ['GET', 'HEAD'], true) ? 'Open' : 'Submit';
            $steps[] = "{$verb} {$uri}";
            if (count($steps) >= 6) {
                break;
            }
        }

        return $steps;
    }

    /** @return array<int, array{title: string, why: string, prompt: string}> */
    private function ruleSuggestions(array $f): array
    {
        $out = [];
        foreach (array_slice($f['tables'], 0, 3) as $t) {
            $status = null;
            foreach ($t['columns'] as $c) {
                if ($c !== 'sub_institute_id' && preg_match(self::STATUS_HINT, $c) === 1) {
                    $status = $c;
                    break;
                }
            }
            $out[] = $status !== null
                ? ['title' => "Summary of {$t['name']} by {$status}", 'why' => 'Shows how many records sit in each state without opening each screen.', 'prompt' => "Read this institute's records from {$t['name']}, count them by {$status}, point out records with missing values, and draft a short report for approval."]
                : ['title' => "Check {$t['name']} for gaps", 'why' => 'Finds records with missing values that are normally found by hand.', 'prompt' => "Read this institute's records from {$t['name']}, count them, point out records with missing values, and draft a short report for approval."];
        }

        return $out;
    }
}
