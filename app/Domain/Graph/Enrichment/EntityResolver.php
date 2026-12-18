<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Resolves extracted entities against existing Knowledge Graph entities,
 * performing exact ID matching, unique-attribute matching, and fuzzy
 * duplicate detection while quarantining ambiguous multi-candidate matches.
 */
final class EntityResolver
{
    private const FUZZY_THRESHOLD = 85.0;

    /**
     * @param  array<string, array<string, mixed>>  $existingEntities  Keyed by canonical node key (e.g. "Label:id")
     * @return array{status: string, target_key: string, similarity: float, candidates?: array<int, array<string, mixed>>}
     */
    public function resolve(ExtractedEntity $entity, array $existingEntities): array
    {
        $exactKey = "{$entity->label}:{$entity->externalId}";
        if (isset($existingEntities[$exactKey])) {
            return [
                'status' => 'matched_existing',
                'target_key' => $exactKey,
                'similarity' => 1.0,
            ];
        }

        $normalizedName = $this->normalizeName($entity->name);
        $uniqueCandidates = [];
        $fuzzyCandidates = [];

        foreach ($existingEntities as $key => $existing) {
            if (($existing['label'] ?? null) !== $entity->label) {
                continue;
            }

            $existingDomain = $existing['attributes']['domain_context'] ?? null;
            if ($existingDomain !== null && $existingDomain !== $entity->domainContext) {
                continue;
            }

            if ($this->matchesUniqueAttribute($entity->attributes, $existing['attributes'] ?? [])) {
                $uniqueCandidates[] = [
                    'key' => $key,
                    'score' => 0.98,
                    'reason' => 'unique_attribute',
                ];
                continue;
            }

            $existingName = $this->normalizeName((string) ($existing['name'] ?? ''));
            if ($normalizedName === '' || $existingName === '') {
                continue;
            }

            if ($normalizedName === $existingName) {
                $fuzzyCandidates[] = [
                    'key' => $key,
                    'score' => 0.95,
                    'reason' => 'exact_normalized_name',
                ];
                continue;
            }

            similar_text($normalizedName, $existingName, $percent);
            if ($percent >= self::FUZZY_THRESHOLD) {
                $fuzzyCandidates[] = [
                    'key' => $key,
                    'score' => round($percent / 100, 4),
                    'reason' => 'fuzzy_name',
                ];
            }
        }

        if (count($uniqueCandidates) > 1) {
            return [
                'status' => 'ambiguous_match',
                'target_key' => '',
                'similarity' => 0.0,
                'candidates' => $uniqueCandidates,
            ];
        }

        if (count($uniqueCandidates) === 1) {
            return [
                'status' => 'merged_duplicate',
                'target_key' => $uniqueCandidates[0]['key'],
                'similarity' => $uniqueCandidates[0]['score'],
            ];
        }

        if (count($fuzzyCandidates) > 1) {
            return [
                'status' => 'ambiguous_match',
                'target_key' => '',
                'similarity' => 0.0,
                'candidates' => $fuzzyCandidates,
            ];
        }

        if (count($fuzzyCandidates) === 1) {
            return [
                'status' => 'merged_duplicate',
                'target_key' => $fuzzyCandidates[0]['key'],
                'similarity' => $fuzzyCandidates[0]['score'],
            ];
        }

        return [
            'status' => 'new_entity',
            'target_key' => $exactKey,
            'similarity' => 0.0,
        ];
    }

    private function normalizeName(string $name): string
    {
        $clean = strtolower(trim($name));
        $clean = preg_replace('/[^a-z0-9\s]/', '', $clean) ?? $clean;

        return preg_replace('/\s+/', ' ', $clean) ?? $clean;
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $existing
     */
    private function matchesUniqueAttribute(array $incoming, array $existing): bool
    {
        foreach (['email', 'enrolment_number', 'code', 'national_id', 'employee_id'] as $uniqueKey) {
            if (! empty($incoming[$uniqueKey]) && ! empty($existing[$uniqueKey])) {
                if (strtolower((string) $incoming[$uniqueKey]) === strtolower((string) $existing[$uniqueKey])) {
                    return true;
                }
            }
        }

        return false;
    }
}
