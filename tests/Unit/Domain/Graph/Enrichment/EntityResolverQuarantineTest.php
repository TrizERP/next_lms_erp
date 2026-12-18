<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph\Enrichment;

use App\Domain\Graph\Enrichment\EntityResolver;
use App\Domain\Graph\Enrichment\ExtractedEntity;
use App\Domain\Graph\Enrichment\GraphEnrichmentEngine;
use App\Domain\Graph\Enrichment\ProvenanceRecord;
use PHPUnit\Framework\TestCase;

final class EntityResolverQuarantineTest extends TestCase
{
    public function test_multiple_fuzzy_candidates_return_ambiguous_match_and_never_auto_merge(): void
    {
        $resolver = new EntityResolver();
        $provenance = new ProvenanceRecord(
            sourceType: 'connector',
            sourceId: 'sis-2',
            sourceName: 'PowerSchool',
            tenant: 'tenant-k12',
            domainContext: 'K-12',
            extractedAt: '2026-12-18T00:00:00Z',
            extractorClass: self::class,
        );

        $existing = [
            'Student:stu-1' => [
                'label' => 'Student',
                'name' => 'Johnathan Smith',
                'attributes' => ['domain_context' => 'K-12'],
            ],
            'Student:stu-2' => [
                'label' => 'Student',
                'name' => 'Jonathan Smithh',
                'attributes' => ['domain_context' => 'K-12'],
            ],
        ];

        $incoming = new ExtractedEntity(
            label: 'Student',
            externalId: 'stu-999',
            name: 'Jonathan Smith',
            attributes: ['domain_context' => 'K-12'],
            domainContext: 'K-12',
            provenance: $provenance,
        );

        $resolution = $resolver->resolve($incoming, $existing);

        $this->assertSame('ambiguous_match', $resolution['status']);
        $this->assertSame('', $resolution['target_key']);
        $this->assertCount(2, $resolution['candidates']);
    }

    public function test_same_email_in_different_tenants_remains_isolated(): void
    {
        $engine = new GraphEnrichmentEngine();

        $engine->enrich('connector', [
            'source_id' => 'hr-1',
            'records' => [
                ['type' => 'Person', 'id' => 'p-1', 'name' => 'Alice', 'attributes' => ['email' => 'alice@example.com']],
            ],
        ], 'tenant-a', 'EB');

        $tenantB = $engine->enrich('connector', [
            'source_id' => 'hr-2',
            'records' => [
                ['type' => 'Person', 'id' => 'p-2', 'name' => 'Alice', 'attributes' => ['email' => 'alice@example.com']],
            ],
        ], 'tenant-b', 'EB');

        $this->assertSame(1, $tenantB->entitiesCreated);
        $this->assertSame(0, $tenantB->duplicatesMerged);
        $this->assertSame(0, $tenantB->quarantinedCount);
    }
}
