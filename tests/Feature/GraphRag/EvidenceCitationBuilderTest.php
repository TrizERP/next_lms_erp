<?php

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\EvidenceCitationBuilder;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Domain\GraphRag\RagEvidenceResult;
use Tests\TestCase;

class EvidenceCitationBuilderTest extends TestCase
{
    private function item(string $id): RagEvidenceItem
    {
        return new RagEvidenceItem(
            evidenceId: $id,
            evidenceType: 'document_chunk',
            productId: 'k12',
            tenantId: 1,
            sourceType: 'test-fixture',
            evidenceContent: 'content for ' . $id,
        );
    }

    public function test_a_real_evidence_id_is_kept(): void
    {
        $a = $this->item('doc:1');
        $result = new RagEvidenceResult([$a], [], 'trace-1');

        $outcome = (new EvidenceCitationBuilder())->validate(['doc:1'], $result);

        $this->assertSame([$a], $outcome['citations']);
        $this->assertSame([], $outcome['droppedAsFabricatedOrUngrounded']);
    }

    public function test_a_fabricated_id_is_dropped_not_substituted(): void
    {
        $a = $this->item('doc:1');
        $result = new RagEvidenceResult([$a], [], 'trace-1');

        $outcome = (new EvidenceCitationBuilder())->validate(['doc:999-never-shown'], $result);

        $this->assertSame([], $outcome['citations']);
        $this->assertSame(['doc:999-never-shown'], $outcome['droppedAsFabricatedOrUngrounded']);
    }

    public function test_duplicate_claimed_refs_are_deduped(): void
    {
        $a = $this->item('doc:1');
        $result = new RagEvidenceResult([$a], [], 'trace-1');

        $outcome = (new EvidenceCitationBuilder())->validate(['doc:1', 'doc:1'], $result);

        $this->assertCount(1, $outcome['citations']);
    }

    public function test_a_mix_of_real_and_fabricated_keeps_only_the_real_one(): void
    {
        $a = $this->item('doc:1');
        $b = $this->item('doc:2');
        $result = new RagEvidenceResult([$a, $b], [], 'trace-1');

        $outcome = (new EvidenceCitationBuilder())->validate(['doc:1', 'fabricated'], $result);

        $this->assertSame(['doc:1'], array_map(static fn (RagEvidenceItem $i): string => $i->evidenceId, $outcome['citations']));
        $this->assertSame(['fabricated'], $outcome['droppedAsFabricatedOrUngrounded']);
    }
}
