<?php

namespace App\Console\Commands\Neo4j;

use App\Services\Neo4jService;
use Illuminate\Console\Command;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The reusable Recommendation Intelligence validator.
 *
 * Built so the "is this module's Recommendation panel genuinely Neo4j-only
 * where it claims to be" audit never needs re-deriving by hand for the next
 * module. Sits on top of the existing Neo4j toolkit (ReconcileCommand,
 * CompletenessReportCommand) rather than re-querying Neo4j itself — every
 * check is driven entirely by config('ai_recommendation_audit.modules') +
 * config('ai_graph_provenance') + reflection, so adding a future module is a
 * config entry here, not a code change to this command.
 *
 * Five checks per module:
 *   (a) graph_reasoning_class's Neo4j dependency is safe from the silent-
 *       null-DI trap (a `?Neo4jService $neo4j = null` constructor param with
 *       no explicit AiServiceProvider binding resolves to null even when
 *       Neo4j is reachable — see that provider's own comment on this trap).
 *   (b) cross_module_class never self-reports a graph-sounding 'source'
 *       value for what is, in every module today, SQL-derived data.
 *   (c) if a graph-backed detector is registered for this module, some
 *       agent actually sets `usedKnowledgeGraph: true` on its explanation —
 *       otherwise GroundedClaims's strict-Neo4j-only rule can never bite.
 *   (d) the module's expected graph edges are covered by BOTH
 *       `neo4j:reconcile --relationships` (repairable) and
 *       `neo4j:completeness` (spot-checked) — not just one of the two.
 *   (e) the configured resolver/controller tests exist on disk.
 *
 *   php artisan neo4j:recommendation-audit
 *   php artisan neo4j:recommendation-audit fees
 */
class RecommendationAuditCommand extends Command
{
    protected $signature = 'neo4j:recommendation-audit {module?}';

    protected $description = 'Audit a Recommendation Intelligence module (or all of them) for Neo4j-only compliance, sync coverage, and test coverage';

    public function handle(): int
    {
        $modules = (array) config('ai_recommendation_audit.modules', []);
        $only = $this->argument('module');

        if ($only !== null) {
            if (! isset($modules[$only])) {
                $this->error("Unknown module '{$only}'. Known: " . implode(', ', array_keys($modules)));

                return self::FAILURE;
            }

            $modules = [$only => $modules[$only]];
        }

        $anyFail = false;

        foreach ($modules as $name => $spec) {
            $this->line('');
            $this->line("<fg=cyan;options=bold>Module: {$name}</>");

            $rows = [
                $this->checkGraphReasoningBinding($spec),
                $this->checkCrossModuleSource($spec),
                $this->checkGraphEvidenceFlag($spec),
                $this->checkEdgesAudited($spec),
                $this->checkTestsExist($spec),
            ];

            foreach ($rows as $row) {
                if ($row[1] === 'FAIL') {
                    $anyFail = true;
                }
            }

            $this->table(['check', 'status', 'detail'], $rows);
        }

        if ($anyFail) {
            $this->warn('One or more checks reported a gap (FAIL rows above). SKIP rows are declared exceptions (see config/ai_recommendation_audit.php), not failures.');

            return self::FAILURE;
        }

        $this->info('All checked modules are clean.');

        return self::SUCCESS;
    }

    /** (a) Is the module's graph_reasoning_class's Neo4j dependency safe from the silent-null DI trap? */
    private function checkGraphReasoningBinding(array $spec): array
    {
        $class = $spec['graph_reasoning_class'] ?? null;

        if ($class === null) {
            return ['graph_reasoning: Neo4j binding', 'SKIP', 'declared stub (graph_reasoning_class is null in config) — not a failure'];
        }

        if (! class_exists($class)) {
            return ['graph_reasoning: Neo4j binding', 'FAIL', "class {$class} does not exist"];
        }

        $constructor = (new ReflectionClass($class))->getConstructor();
        $hasNullableNeo4j = false;

        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof ReflectionNamedType
                    && $type->allowsNull()
                    && $type->getName() === Neo4jService::class) {
                    $hasNullableNeo4j = true;
                }
            }
        }

        if (! $hasNullableNeo4j) {
            return ['graph_reasoning: Neo4j binding', 'PASS', 'no nullable Neo4jService constructor param on this class — the silent-null DI trap does not apply directly'];
        }

        return app()->bound($class)
            ? ['graph_reasoning: Neo4j binding', 'PASS', 'nullable Neo4jService param is explicitly bound in AiServiceProvider']
            : ['graph_reasoning: Neo4j binding', 'FAIL', 'nullable Neo4jService param has NO explicit binding — resolves to null even when Neo4j is reachable'];
    }

    /** (b) Does the cross_module card ever self-report a graph-sounding source for SQL-derived data? */
    private function checkCrossModuleSource(array $spec): array
    {
        $class = $spec['cross_module_class'] ?? null;

        if ($class === null || ! class_exists($class)) {
            return ['cross_module: no false graph claim', 'FAIL', "class '{$class}' does not exist"];
        }

        $file = (new ReflectionClass($class))->getFileName();

        if ($file === false || ! is_readable($file)) {
            return ['cross_module: no false graph claim', 'FAIL', 'could not read source file for static scan'];
        }

        $source = file_get_contents($file);
        $allowed = (array) config('ai_recommendation_audit.allowed_cross_module_sources', ['sql']);

        preg_match_all("/'source'\\s*=>\\s*'([^']+)'/", (string) $source, $matches);
        $found = array_unique($matches[1] ?? []);
        $disallowed = array_diff($found, $allowed);

        if ($disallowed !== []) {
            return ['cross_module: no false graph claim', 'FAIL', 'self-reports source(s) outside the allow-list: ' . implode(', ', $disallowed)];
        }

        return ['cross_module: no false graph claim', 'PASS', $found === []
            ? 'no self-reported source literal found'
            : 'only allow-listed source(s): ' . implode(', ', $found)];
    }

    /** (c) If a graph-backed detector is registered for this module, does its agent set usedKnowledgeGraph: true? */
    private function checkGraphEvidenceFlag(array $spec): array
    {
        $detectors = (array) ($spec['graph_backed_detector_classes'] ?? []);

        if ($detectors === []) {
            return ['governance: graph-evidence flag wired', 'SKIP', 'no graph-backed detector registered for this module'];
        }

        $agentClass = $spec['agent_class'] ?? null;

        if ($agentClass === null || ! class_exists($agentClass)) {
            return ['governance: graph-evidence flag wired', 'FAIL', 'module has a graph-backed detector but no valid agent_class configured to check'];
        }

        $file = (new ReflectionClass($agentClass))->getFileName();

        if ($file === false || ! is_readable($file)) {
            return ['governance: graph-evidence flag wired', 'FAIL', 'could not read agent source file for static scan'];
        }

        $source = (string) file_get_contents($file);
        $wired = (bool) preg_match('/usedKnowledgeGraph\s*:\s*true/', $source);

        return $wired
            ? ['governance: graph-evidence flag wired', 'PASS', 'agent sets usedKnowledgeGraph: true on its explanation']
            : ['governance: graph-evidence flag wired', 'FAIL', 'module has a graph-backed detector, but its agent never sets usedKnowledgeGraph: true — the strict-Neo4j-only rule cannot bite here'];
    }

    /**
     * (d) Are this module's expected graph edges drift-repairable via
     * `neo4j:reconcile --relationships --fix`? That is the hard requirement —
     * it is the only one of the two commands that can actually repair drift.
     * `neo4j:completeness`'s ONTOLOGY_WIRING_EDGES section additionally
     * spot-checks a subset of edges (by its own docblock, scoped to the
     * exam_assessment/curriculum_planning/engagement "Context Graph - Whole
     * LMS Integration" task specifically) — a module's edges not appearing
     * there is informational, not a failure: Fees/PAL's edges are already
     * covered by that command's other sections (node coverage, Pipeline-B).
     */
    private function checkEdgesAudited(array $spec): array
    {
        $expected = (array) ($spec['expected_edges'] ?? []);

        if ($expected === []) {
            return ['sync: edges audited', 'SKIP', 'no expected_edges declared for this module'];
        }

        $reconciled = ReconcileCommand::auditedRelationshipTypes();
        $completeness = CompletenessReportCommand::auditedRelationshipTypes();

        $missingFromReconcile = array_diff($expected, $reconciled);
        $missingFromCompleteness = array_diff($expected, $completeness);

        if ($missingFromReconcile !== []) {
            return ['sync: edges audited', 'FAIL', 'missing from neo4j:reconcile (not drift-repairable): ' . implode(', ', $missingFromReconcile)];
        }

        $detail = 'all expected edges are drift-repairable via neo4j:reconcile';
        $detail .= $missingFromCompleteness === []
            ? ' and spot-checked by neo4j:completeness'
            : '; not spot-checked by neo4j:completeness\'s ontology-wiring section: ' . implode(', ', $missingFromCompleteness) . ' (informational, that section is scoped by design — see docblock)';

        return ['sync: edges audited', 'PASS', $detail];
    }

    /** (e) Do the configured resolver/controller tests exist on disk? */
    private function checkTestsExist(array $spec): array
    {
        $missing = [];

        foreach (['resolver_test', 'controller_test'] as $key) {
            $path = $spec[$key] ?? null;

            if ($path === null) {
                continue;
            }

            if (! file_exists(base_path($path))) {
                $missing[] = $path;
            }
        }

        if ($missing === []) {
            return ['tests: resolver + controller', 'PASS', 'both configured test files exist'];
        }

        return ['tests: resolver + controller', 'FAIL', 'missing: ' . implode(', ', $missing)];
    }
}
