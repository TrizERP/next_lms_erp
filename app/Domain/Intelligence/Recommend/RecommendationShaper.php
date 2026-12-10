<?php

namespace App\Domain\Intelligence\Recommend;

/**
 * Reshapes a next-best-action resolver's array into the /v1/recommend `data` block (ResultData).
 *
 * Deliberately a pure function of the resolver's output: it adds no ranking, no wording and no confidence of its
 * own. Fields the resolvers do not produce (rationale, workflow keys) are left out rather than invented; the
 * workflow key in particular is an internal detail the module's own screen trims for some audiences, so the
 * gateway never hands it to a product.
 */
final class RecommendationShaper
{
    private const MAX_LABEL = 200;

    /**
     * @param  array{available?: bool, reason?: ?string, top_pick?: ?array<string, mixed>}  $resolved
     * @return array{result: array<string, mixed>, confidence: ?float, sources: array<int, array<string, string>>, model_used: null, requires_approval: bool}
     */
    public static function shape(array $resolved, bool $includeSources): array
    {
        $pick = $resolved['top_pick'] ?? null;

        if (! ($resolved['available'] ?? false) || ! is_array($pick)) {
            return [
                'result' => [
                    'available' => false,
                    'reason' => isset($resolved['reason']) ? (string) $resolved['reason'] : 'There is nothing to recommend.',
                    'recommendations' => [],
                ],
                'confidence' => null,
                'sources' => [],
                'model_used' => null,
                'requires_approval' => false,
            ];
        }

        $kind = (string) ($pick['source'] ?? 'recommendation');
        $confidence = isset($pick['confidence']) ? (float) $pick['confidence'] : null;
        // A case is not a recommendation: it has no approval flag, so it can never claim to need (or skip) one.
        $requiresApproval = $kind === 'recommendation' && (bool) ($pick['requires_approval'] ?? false);

        $item = [
            'id' => $kind . ':' . (string) ($pick['id'] ?? ''),
            'action' => (string) ($pick['title'] ?? ''),
            'priority' => 1,
            'confidence' => $confidence,
            'requires_approval' => $requiresApproval,
            'kind' => $kind,
            'risk_level' => isset($pick['risk_level']) ? (string) $pick['risk_level'] : null,
            'status' => isset($pick['status']) ? (string) $pick['status'] : null,
        ];

        if (isset($pick['subject_entity_key'], $pick['subject_id'])) {
            $item['subject'] = ['entity' => (string) $pick['subject_entity_key'], 'id' => (string) $pick['subject_id']];
        }

        return [
            'result' => ['available' => true, 'reason' => null, 'recommendations' => [$item]],
            'confidence' => $confidence,
            'sources' => $includeSources ? self::sources($pick) : [],
            'model_used' => null,
            'requires_approval' => $requiresApproval,
        ];
    }

    /**
     * @param  array<string, mixed>  $pick
     * @return array<int, array<string, string>>
     */
    private static function sources(array $pick): array
    {
        $sources = [];

        foreach ((array) ($pick['evidence_records'] ?? []) as $record) {
            if (! is_array($record) || ! isset($record['id'])) {
                continue;
            }

            $source = ['type' => 'record', 'ref' => 'ai_evidence:' . (string) $record['id']];
            if (isset($record['summary']) && $record['summary'] !== '') {
                $source['label'] = mb_substr((string) $record['summary'], 0, self::MAX_LABEL);
            }
            $sources[] = $source;
        }

        return $sources;
    }
}
