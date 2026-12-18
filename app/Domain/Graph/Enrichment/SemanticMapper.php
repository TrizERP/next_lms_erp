<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use App\Domain\Graph\GraphVocabulary;

/**
 * Maps domain-specific raw labels and relationship types from K-12, G2G, and EB
 * into canonical GraphVocabulary labels and relationship types.
 */
final class SemanticMapper
{
    /** @var array<string, array<string, string>> */
    private const DOMAIN_LABEL_ALIASES = [
        'K-12' => [
            'school' => 'Organization',
            'district' => 'Organization',
            'grade' => 'Standard',
            'class' => 'Standard',
            'pupil' => 'Student',
            'learner' => 'Student',
            'teacher' => 'Person',
            'educator' => 'Person',
            'course' => 'Subject',
            'curriculum' => 'KnowledgeAsset',
        ],
        'G2G' => [
            'agency' => 'Organization',
            'ministry' => 'Organization',
            'directorate' => 'Department',
            'division' => 'Department',
            'officer' => 'Person',
            'official' => 'Person',
            'regulation' => 'Policy',
            'mandate' => 'Policy',
            'initiative' => 'Capability',
            'program' => 'Capability',
        ],
        'EB' => [
            'enterprise' => 'Organization',
            'company' => 'Organization',
            'business_unit' => 'Department',
            'team' => 'Department',
            'employee' => 'Person',
            'staff' => 'Person',
            'kpi' => 'Outcome',
            'okr' => 'Capability',
            'sop' => 'Policy',
            'playbook' => 'KnowledgeAsset',
        ],
    ];

    /** @var array<string, string> */
    private const RELATIONSHIP_ALIASES = [
        'belongs_to_department' => 'works_in',
        'member_of' => 'works_in',
        'attends' => 'enrolled_in',
        'enrolled' => 'enrolls',
        'part_of' => 'has_department',
        'governs' => 'has_department',
        'supports' => 'has_result',
        'triggers' => 'has_result',
    ];

    public function mapLabel(string $rawLabel, string $domainContext): string
    {
        if (isset(GraphVocabulary::LABEL_FAMILY[$rawLabel])) {
            return $rawLabel;
        }

        $normalized = strtolower(trim($rawLabel));
        $domainMap = self::DOMAIN_LABEL_ALIASES[$domainContext] ?? [];

        if (isset($domainMap[$normalized])) {
            return $domainMap[$normalized];
        }

        // Case-insensitive fallback against canonical GraphVocabulary labels
        foreach (array_keys(GraphVocabulary::LABEL_FAMILY) as $canonical) {
            if (strtolower($canonical) === $normalized) {
                return $canonical;
            }
        }

        return $rawLabel;
    }

    public function mapRelationship(string $rawType): string
    {
        if (isset(GraphVocabulary::RELATIONSHIPS[$rawType])) {
            return $rawType;
        }

        $normalized = strtolower(trim($rawType));

        return self::RELATIONSHIP_ALIASES[$normalized] ?? $normalized;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function normalizeAttributes(array $attributes, string $domainContext): array
    {
        $normalized = [];
        foreach ($attributes as $key => $value) {
            $cleanKey = strtolower(str_replace([' ', '-'], '_', (string) $key));
            $normalized[$cleanKey] = $value;
        }
        $normalized['domain_context'] = $domainContext;

        return $normalized;
    }
}
