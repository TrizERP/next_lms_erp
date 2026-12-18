<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Enrichment;

use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use PHPUnit\Framework\TestCase;

final class GraphEnrichmentEngineTest extends TestCase
{
    public function test_k12_connector_enrichment_with_semantic_mapping_and_provenance(): void
    {
        $engine = new GraphEnrichmentEngine();

        $result = $engine->enrich('connector', [
            'source_id' => 'sis-001',
            'source_name' => 'PowerSchool SIS',
            'records' => [
                [
                    'type' => 'school',
                    'id' => 'sch-10',
                    'name' => 'Oakridge High School',
                    'attributes' => ['code' => 'OHS-10'],
                ],
                [
                    'type' => 'pupil',
                    'id' => 'stu-101',
                    'name' => 'Aarav Sharma',
                    'attributes' => ['enrolment_number' => 'ENR-2026-101'],
                    'relationships' => [
                        [
                            'type' => 'attends',
                            'target_type' => 'school',
                            'target_id' => 'sch-10',
                        ],
                    ],
                ],
            ],
        ], 'tenant-k12', 'K-12');

        $this->assertSame(2, $result->entitiesCreated);
        $this->assertSame(1, $result->relationshipsAdded);
        $this->assertSame(0, $result->rejectedCount);

        $snapshot = $engine->snapshot('tenant-k12');
        $this->assertArrayHasKey('Organization:sch-10', $snapshot['nodes']);
        $this->assertArrayHasKey('Student:stu-101', $snapshot['nodes']);
        $this->assertSame('connector', $snapshot['nodes']['Student:stu-101']['provenance'][0]['source_type']);
        $this->assertGreaterThanOrEqual(0.85, $snapshot['nodes']['Student:stu-101']['confidence']);
        $this->assertArrayHasKey('Student:stu-101-[:enrolled_in]->Organization:sch-10', $snapshot['edges']);
    }

    public function test_g2g_document_enrichment_maps_policy_and_capability(): void
    {
        $engine = new GraphEnrichmentEngine();

        $result = $engine->enrich('document', [
            'document_id' => 'doc-g2g-77',
            'document_type' => 'regulation',
            'title' => 'Digital Public Infrastructure Mandate 2026',
            'content' => 'All ministries must adopt interoperable identity standards.',
            'mentions' => [
                [
                    'type' => 'initiative',
                    'id' => 'cap-dpi-1',
                    'name' => 'Interoperable Identity',
                    'attributes' => ['priority' => 'high'],
                ],
            ],
        ], 'tenant-g2g', 'G2G');

        $this->assertSame(2, $result->entitiesCreated);
        $this->assertSame(0, $result->rejectedCount);

        $snapshot = $engine->snapshot('tenant-g2g');
        $this->assertArrayHasKey('Policy:doc-g2g-77', $snapshot['nodes']);
        $this->assertArrayHasKey('Capability:cap-dpi-1', $snapshot['nodes']);
    }

    public function test_eb_system_activity_and_incremental_duplicate_resolution(): void
    {
        $engine = new GraphEnrichmentEngine();

        // Initial connector load
        $engine->enrich('connector', [
            'source_id' => 'erp-1',
            'records' => [
                [
                    'type' => 'enterprise',
                    'id' => 'org-eb-1',
                    'name' => 'Acme Global Corp',
                    'attributes' => ['code' => 'ACME-01'],
                ],
            ],
        ], 'tenant-eb', 'EB');

        // Duplicate entity with different external ID but matching unique code attribute
        $dupResult = $engine->enrich('connector', [
            'source_id' => 'crm-2',
            'records' => [
                [
                    'type' => 'company',
                    'id' => 'crm-org-999',
                    'name' => 'Acme Global Corporation',
                    'attributes' => ['code' => 'ACME-01', 'region' => 'APAC'],
                ],
            ],
        ], 'tenant-eb', 'EB');

        $this->assertSame(0, $dupResult->entitiesCreated);
        $this->assertSame(1, $dupResult->duplicatesMerged);

        // Incremental system activity enrichment
        $actResult = $engine->enrich('system_activity', [
            'activity_id' => 'act-500',
            'event' => 'kpi_alert',
            'events' => [
                [
                    'entity_type' => 'kpi',
                    'entity_id' => 'out-eb-1',
                    'entity_name' => 'Q4 Revenue Target',
                    'attributes' => ['status' => 'at_risk'],
                ],
            ],
        ], 'tenant-eb', 'EB');

        $this->assertSame(1, $actResult->entitiesCreated);

        $snapshot = $engine->snapshot('tenant-eb');
        $this->assertCount(2, $snapshot['nodes']);
        $this->assertSame('APAC', $snapshot['nodes']['Organization:org-eb-1']['attributes']['region']);
        $this->assertCount(2, $snapshot['nodes']['Organization:org-eb-1']['provenance']);
        $this->assertArrayHasKey('Outcome:out-eb-1', $snapshot['nodes']);
    }

    public function test_validator_rejects_unknown_labels_and_self_loops(): void
    {
        $engine = new GraphEnrichmentEngine();

        $result = $engine->enrich('connector', [
            'source_id' => 'bad-src',
            'records' => [
                [
                    'type' => 'AlienArtifact',
                    'id' => 'x-1',
                    'name' => 'Unknown Thing',
                    'relationships' => [
                        [
                            'type' => 'works_in',
                            'target_type' => 'AlienArtifact',
                            'target_id' => 'x-1',
                        ],
                    ],
                ],
            ],
        ], 'tenant-k12', 'K-12');

        $this->assertSame(0, $result->entitiesCreated);
        $this->assertSame(0, $result->relationshipsAdded);
        $this->assertSame(2, $result->rejectedCount);
    }
}
