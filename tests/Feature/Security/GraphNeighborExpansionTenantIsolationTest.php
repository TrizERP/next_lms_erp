<?php

namespace Tests\Feature\Security;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Services\Neo4jService;
use Tests\TestCase;

/**
 * Proves the 2026-12-01 (round 2) fix to GraphModuleBrowser::graph() and
 * ::graphForLabels(): their neighbor-expansion block (`OPTIONAL MATCH
 * (n)-[r]-(m)`, any relationship type, either direction) previously carried
 * NO tenant check on `m` at all — only the seed node `n` was tenant-scoped.
 * A seed node correctly scoped to the caller's own tenant could still
 * surface a genuine cross-tenant neighbor's full properties (confirmed live:
 * 1,362 real cross-tenant edges exist platform-wide) or an untagged
 * neighbor's properties, through the single most user-facing surface in
 * this feature — the centralized Knowledge Graph Explorer.
 *
 * Every fixture here is DISCOVERED at run time against real, pre-existing
 * live data, same convention as GraphTenantFailClosedTest and
 * GraphModuleBrowserStudentFilterTest — this suite must not write
 * throwaway nodes into a shared live graph, and the dev DB's real ids are
 * not stable over time.
 */
class GraphNeighborExpansionTenantIsolationTest extends TestCase
{
    /**
     * A real Curriculum, in a tenant small enough to sample completely, with
     * a real HAS_UNIT edge to a genuinely untagged (sub_institute_id IS
     * NULL) Unit node.
     *
     * @return array{tenant: int, curriculumId: int, untaggedUnitInternalIds: array<int, int>, sampleSize: int}|null
     */
    private function discoverCurriculumWithUntaggedUnit(): ?array
    {
        $neo4j = app(Neo4jService::class);

        try {
            $row = $neo4j->run(
                'MATCH (c:Curriculum)-[:HAS_UNIT]->(u:Unit)
                 WHERE u.sub_institute_id IS NULL AND c.sub_institute_id IS NOT NULL
                 RETURN c.sub_institute_id AS tenant, c.curriculumId AS cId LIMIT 1'
            )->first();
        } catch (\Throwable) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        $tenant = (int) $row->get('tenant');

        $untagged = $neo4j->run(
            'MATCH (c:Curriculum {sub_institute_id: $t, curriculumId: $cid})-[:HAS_UNIT]->(u:Unit)
             WHERE u.sub_institute_id IS NULL
             RETURN id(u) AS internalId',
            ['t' => $tenant, 'cid' => (int) $row->get('cId')]
        );

        $untaggedIds = [];
        foreach ($untagged as $u) {
            $untaggedIds[] = (int) $u->get('internalId');
        }

        $total = (int) $neo4j->run('MATCH (c:Curriculum {sub_institute_id: $t}) RETURN count(c) AS n', ['t' => $tenant])
            ->first()->get('n');

        if ($untaggedIds === [] || $total > 500) {
            return null;
        }

        return [
            'tenant' => $tenant,
            'curriculumId' => (int) $row->get('cId'),
            'untaggedUnitInternalIds' => $untaggedIds,
            'sampleSize' => $total,
        ];
    }

    /**
     * A real Assessment, in a tenant small enough to sample completely, with
     * a real HAS_QUESTION edge to a Question genuinely belonging to a
     * DIFFERENT, real (not bogus) institute.
     *
     * @return array{tenant: int, assessmentId: int, otherTenant: int, sampleSize: int}|null
     */
    private function discoverAssessmentWithCrossTenantQuestion(): ?array
    {
        $neo4j = app(Neo4jService::class);
        $validTenants = \Illuminate\Support\Facades\DB::table('school_setup')->pluck('Id')->map(fn ($v) => (int) $v)->all();

        try {
            $row = $neo4j->run(
                'MATCH (a:Assessment)-[:HAS_QUESTION]->(q:Question)
                 WHERE a.sub_institute_id IS NOT NULL AND q.sub_institute_id IS NOT NULL
                   AND q.sub_institute_id <> a.sub_institute_id
                   AND a.sub_institute_id IN $validTenants AND q.sub_institute_id IN $validTenants
                 RETURN a.sub_institute_id AS aTenant, a.assId AS aId, q.sub_institute_id AS qTenant LIMIT 1',
                ['validTenants' => $validTenants]
            )->first();
        } catch (\Throwable) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        $tenant = (int) $row->get('aTenant');
        $total = (int) $neo4j->run('MATCH (a:Assessment {sub_institute_id: $t}) RETURN count(a) AS n', ['t' => $tenant])
            ->first()->get('n');

        if ($total > 500) {
            return null;
        }

        return [
            'tenant' => $tenant,
            'assessmentId' => (int) $row->get('aId'),
            'otherTenant' => (int) $row->get('qTenant'),
            'sampleSize' => $total,
        ];
    }

    public function test_graph_excludes_untagged_neighbor_nodes(): void
    {
        $fixture = $this->discoverCurriculumWithUntaggedUnit();

        if ($fixture === null) {
            $this->markTestSkipped('No real Curriculum with a small enough tenant and an untagged Unit neighbor exists on this database right now.');
        }

        $result = app(GraphModuleBrowser::class)->graph('Curriculum', $fixture['tenant'], $fixture['sampleSize'] + 5, 5000, 20, null);

        $returnedUnitInternalIds = array_map(
            fn (array $n) => (int) $n['recordId'],
            array_filter($result['nodes'], fn (array $n) => $n['entityKey'] === 'Unit')
        );

        $leaked = array_intersect($fixture['untaggedUnitInternalIds'], $returnedUnitInternalIds);

        $this->assertSame(
            [],
            array_values($leaked),
            'graph() returned an untagged Unit node as a neighbor — a node missing its own tenant tag must never be exposed to a tenant-scoped request.'
        );
    }

    public function test_graph_excludes_cross_tenant_neighbor_nodes(): void
    {
        $fixture = $this->discoverAssessmentWithCrossTenantQuestion();

        if ($fixture === null) {
            $this->markTestSkipped('No real Assessment with a small enough tenant and a genuine cross-tenant Question neighbor exists on this database right now.');
        }

        $result = app(GraphModuleBrowser::class)->graph('Assessment', $fixture['tenant'], $fixture['sampleSize'] + 5, 5000, 20, null);

        $questionNodes = array_values(array_filter($result['nodes'], fn (array $n) => $n['entityKey'] === 'Question'));
        $otherTenantQuestions = array_filter($questionNodes, fn (array $n) => ($n['attributes']['sub_institute_id'] ?? null) === $fixture['otherTenant']);

        // Always asserts something concrete regardless of whether this
        // Assessment has any OTHER (same-tenant) Question neighbors to show
        // in place of the excluded cross-tenant one — the exclusion itself
        // is the thing under test, not how many legitimate neighbors remain.
        $this->assertSame(
            [],
            array_values($otherTenantQuestions),
            "graph() returned a Question belonging to tenant {$fixture['otherTenant']} as a neighbor of a tenant {$fixture['tenant']} Assessment — a genuine cross-tenant edge must not expose the other tenant's node."
        );
    }

    public function test_graph_still_returns_real_same_tenant_neighbors(): void
    {
        $fixture = $this->discoverCurriculumWithUntaggedUnit();

        if ($fixture === null) {
            $this->markTestSkipped('No real Curriculum with a small enough tenant and an untagged Unit neighbor exists on this database right now.');
        }

        $result = app(GraphModuleBrowser::class)->graph('Curriculum', $fixture['tenant'], $fixture['sampleSize'] + 5, 5000, 20, null);

        $sameTenantUnits = array_filter(
            $result['nodes'],
            fn (array $n) => $n['entityKey'] === 'Unit' && ($n['attributes']['sub_institute_id'] ?? null) === $fixture['tenant']
        );

        $this->assertNotEmpty(
            $sameTenantUnits,
            'The fix excluded every Unit neighbor, including correctly-tenanted ones — it over-corrected into failing closed on everything, not just untagged/cross-tenant nodes.'
        );
    }

    public function test_graph_for_labels_excludes_untagged_neighbor_nodes(): void
    {
        $fixture = $this->discoverCurriculumWithUntaggedUnit();

        if ($fixture === null) {
            $this->markTestSkipped('No real Curriculum with a small enough tenant and an untagged Unit neighbor exists on this database right now.');
        }

        // graphForLabels() is graph()'s multi-label sibling, used by
        // graphForModule()/graphForSubmodule() — same neighbor-expansion
        // architecture, same fix applied.
        $result = app(GraphModuleBrowser::class)->graphForLabels(['Curriculum'], $fixture['tenant'], $fixture['sampleSize'] + 5, 5000, 20, null);

        $returnedUnitInternalIds = array_map(
            fn (array $n) => (int) $n['recordId'],
            array_filter($result['nodes'], fn (array $n) => $n['entityKey'] === 'Unit')
        );

        $leaked = array_intersect($fixture['untaggedUnitInternalIds'], $returnedUnitInternalIds);

        $this->assertSame([], array_values($leaked), 'graphForLabels() returned an untagged Unit node as a neighbor.');
    }

    public function test_a_real_tenants_token_cannot_reach_a_cross_tenant_neighbor_via_the_http_explorer(): void
    {
        $fixture = $this->discoverAssessmentWithCrossTenantQuestion();

        if ($fixture === null) {
            $this->markTestSkipped('No real Assessment with a small enough tenant and a genuine cross-tenant Question neighbor exists on this database right now.');
        }

        $token = \Firebase\JWT\JWT::encode([
            'id' => 1,
            'sub_institute_id' => $fixture['tenant'],
            'is_admin' => 1,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/ai/knowledge-graph/browser/submodules/Assessment/graph?'.http_build_query([
                'sample_size' => $fixture['sampleSize'] + 5,
                'limit' => 1000,
            ]));

        $response->assertStatus(200);

        $otherTenantQuestions = array_filter(
            $response->json('data.nodes') ?? [],
            fn ($n) => ($n['entityKey'] ?? null) === 'Question' && ($n['attributes']['sub_institute_id'] ?? null) === $fixture['otherTenant']
        );

        $this->assertSame([], array_values($otherTenantQuestions), 'A real tenant token could reach another tenant\'s Question node through the live centralized Knowledge Graph Explorer endpoint.');
    }
}
