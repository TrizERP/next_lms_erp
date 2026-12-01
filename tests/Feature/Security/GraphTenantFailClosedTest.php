<?php

namespace Tests\Feature\Security;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Services\Mcp\McpRequestContext;
use App\Services\Neo4jService;
use Firebase\JWT\JWT;
use Tests\TestCase;

/**
 * Proves the 2026-12-01 tenant-isolation fix: GraphQueryService (4 call
 * sites) and GraphModuleBrowser (5 call sites) used to filter tenant-scoped
 * traversal as `($tenantId IS NULL OR node.sub_institute_id IS NULL OR
 * node.sub_institute_id = $tenantId)` — the middle clause meant a node
 * missing its own tenant tag was returned to EVERY tenant's request, not
 * none. All 9 locations now read `($tenantId IS NULL OR node.sub_institute_id
 * = $tenantId)`: fail closed on an untagged node, fail open only on a
 * genuine null $tenantId (an explicit upstream "see everything" choice,
 * e.g. a real platform super-admin).
 *
 * Every fixture here is DISCOVERED at run time against real, pre-existing
 * live data — same convention as GraphModuleBrowserStudentFilterTest
 * ("this suite must not write throwaway nodes into a shared live graph",
 * and the dev DB's real ids are not stable over time). Nothing is written,
 * modified, or deleted in Neo4j by this file.
 */
class GraphTenantFailClosedTest extends TestCase
{
    // ------------------------------------------------------------ fixtures

    /** One real node, of a known-safe label, with no recorded tenant. */
    private function discoverUntaggedNode(): ?array
    {
        $neo4j = app(Neo4jService::class);

        foreach (['Question' => 'qId', 'Unit' => 'unitId', 'Subject' => 'subId'] as $label => $key) {
            try {
                $row = $neo4j->run(
                    "MATCH (n:`{$label}`) WHERE n.sub_institute_id IS NULL RETURN n.`{$key}` AS keyValue LIMIT 1"
                )->first();
            } catch (\Throwable) {
                continue;
            }

            if ($row !== null && $row->get('keyValue') !== null) {
                return ['label' => $label, 'id' => (string) $row->get('keyValue')];
            }
        }

        return null;
    }

    /**
     * A real (Assessment)-[:HAS_QUESTION]->(Question) pair where the target
     * Question has no recorded tenant — the exact shape AssessmentContextService's
     * GraphQueryService::neighbours('exam_paper', ..., 'has_question', ...) call walks.
     *
     * @return array{assessmentId: int, tenant: int, untaggedQuestionId: int}|null
     */
    private function discoverAssessmentWithUntaggedQuestion(): ?array
    {
        $neo4j = app(Neo4jService::class);

        try {
            $row = $neo4j->run(
                'MATCH (a:Assessment)-[:HAS_QUESTION]->(q:Question)
                 WHERE q.sub_institute_id IS NULL AND a.sub_institute_id IS NOT NULL
                 RETURN a.assId AS assId, a.sub_institute_id AS tenant, q.qId AS qId LIMIT 1'
            )->first();
        } catch (\Throwable) {
            return null;
        }

        if ($row === null) {
            return null;
        }

        return [
            'assessmentId' => (int) $row->get('assId'),
            'tenant' => (int) $row->get('tenant'),
            'untaggedQuestionId' => (int) $row->get('qId'),
        ];
    }

    private function scopeFor(?int $tenant): McpRequestContext
    {
        return new McpRequestContext(
            userId: 1,
            role: 'admin',
            selectedInstituteId: $tenant,
            allowedInstituteIds: $tenant !== null ? [$tenant] : [],
            userProfileId: null,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );
    }

    // ------------------------------------------------------------ node ownership

    public function test_an_untagged_node_is_not_returned_to_a_real_tenants_node_detail_request(): void
    {
        $fixture = $this->discoverUntaggedNode();

        if ($fixture === null) {
            $this->markTestSkipped('No untagged node of a known-safe label exists on this database right now.');
        }

        // Any real, concrete tenant id — the untagged node belongs to none of
        // them, which is exactly the point.
        $result = app(GraphModuleBrowser::class)->nodeDetail($fixture['label'], $fixture['id'], 1);

        $this->assertNull($result['node'], "An untagged {$fixture['label']} node was returned to tenant 1's node-detail request — the fail-closed fix did not hold.");
    }

    public function test_an_untagged_node_is_still_reachable_with_no_tenant_restriction(): void
    {
        $fixture = $this->discoverUntaggedNode();

        if ($fixture === null) {
            $this->markTestSkipped('No untagged node of a known-safe label exists on this database right now.');
        }

        // $tenantId = null is the one legitimate "see everything" case — a
        // real platform super-admin's own, explicit choice, not a property of
        // the node. This must keep working after the fix.
        $result = app(GraphModuleBrowser::class)->nodeDetail($fixture['label'], $fixture['id'], null);

        $this->assertNotNull($result['node'], 'A genuine null-tenant (admin, see-everything) request could not find a real node — the fix over-corrected and broke admin access.');
    }

    // ------------------------------------------------------------ relationship ownership

    public function test_relationship_traversal_excludes_an_untagged_target_node(): void
    {
        $fixture = $this->discoverAssessmentWithUntaggedQuestion();

        if ($fixture === null) {
            $this->markTestSkipped('No real (Assessment)-[:HAS_QUESTION]->(Question) pair with an untagged target exists on this database right now.');
        }

        $context = $this->scopeFor($fixture['tenant']);
        $neighbours = app(GraphQueryService::class)->neighbours('exam_paper', $fixture['assessmentId'], 'has_question', $context, 100);

        $returnedIds = array_map(fn ($n) => (int) $n->id, $neighbours);

        $this->assertNotContains(
            $fixture['untaggedQuestionId'],
            $returnedIds,
            "Assessment #{$fixture['assessmentId']} (tenant {$fixture['tenant']})'s real traversal returned untagged Question #{$fixture['untaggedQuestionId']} — a node with no recorded tenant must not be exposed to a tenant-scoped relationship walk."
        );
    }

    public function test_relationship_traversal_still_returns_correctly_tenanted_neighbours(): void
    {
        $fixture = $this->discoverAssessmentWithUntaggedQuestion();

        if ($fixture === null) {
            $this->markTestSkipped('No real (Assessment)-[:HAS_QUESTION]->(Question) pair with an untagged target exists on this database right now.');
        }

        $context = $this->scopeFor($fixture['tenant']);
        $neighbours = app(GraphQueryService::class)->neighbours('exam_paper', $fixture['assessmentId'], 'has_question', $context, 100);

        // The fix must not be so aggressive it starts excluding real,
        // correctly-tenanted data too — this Assessment has other, properly
        // tenanted questions, which must still come back.
        $this->assertNotEmpty($neighbours, 'The fix excluded every neighbour, including correctly-tenanted ones — it over-corrected into failing closed on everything, not just untagged nodes.');

        foreach ($neighbours as $n) {
            $this->assertNotSame($fixture['untaggedQuestionId'], (int) $n->id);
        }
    }

    // ------------------------------------------------------------ unauthorized cross-tenant access, end to end

    public function test_a_real_tenants_token_cannot_resolve_an_untagged_node_via_the_http_api(): void
    {
        $fixture = $this->discoverUntaggedNode();

        if ($fixture === null) {
            $this->markTestSkipped('No untagged node of a known-safe label exists on this database right now.');
        }

        $token = JWT::encode([
            'id' => 1,
            'sub_institute_id' => 1,
            'is_admin' => 0,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson("/api/ai/knowledge-graph/browser/node/{$fixture['label']}/{$fixture['id']}");

        $response->assertStatus(200);
        $this->assertNull($response->json('data.node'), "A real tenant's token could resolve an untagged {$fixture['label']} node through the live HTTP endpoint — the fail-closed fix did not hold end to end.");
    }
}
