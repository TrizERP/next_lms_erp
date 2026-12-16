<?php

namespace App\Domain\GraphRag;

/**
 * Validates a model's claimed evidence references against the real
 * evidenceIds it was actually shown — the same anti-hallucination discipline
 * `ContentKnowledgeAnswerer`'s passage-number citations and the sibling
 * products' `AskJudge`/`GroundedClaims` already use (a reference is kept
 * only when it names an item the model was shown; anything else is
 * dropped, never substituted with "cite everything").
 */
final class EvidenceCitationBuilder
{
    /**
     * @param  array<int, string>  $claimedRefs
     * @return array{citations: array<int, RagEvidenceItem>, droppedAsFabricatedOrUngrounded: array<int, string>}
     */
    public function validate(array $claimedRefs, RagEvidenceResult $evidence): array
    {
        $citations = [];
        $dropped = [];
        $seen = [];

        foreach (array_unique($claimedRefs) as $ref) {
            if (! is_string($ref) || $ref === '' || isset($seen[$ref])) {
                continue;
            }

            $seen[$ref] = true;
            $item = $evidence->findByEvidenceId($ref);

            if ($item === null) {
                $dropped[] = $ref;

                continue;
            }

            $citations[] = $item;
        }

        return ['citations' => $citations, 'droppedAsFabricatedOrUngrounded' => $dropped];
    }
}
