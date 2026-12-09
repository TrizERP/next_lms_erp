<?php

namespace App\Domain\Intelligence\Generate;

/**
 * The validated `input` of POST /v1/generate in template mode. Built only by TemplateInputRules.
 */
final class TemplateRequest
{
    /**
     * @param  array<string, mixed>  $variables
     */
    public function __construct(
        public readonly string $templateKey,
        public readonly string $purpose,
        public readonly array $variables,
        public readonly ?string $subjectEntity,
        public readonly ?int $subjectId,
        public readonly ?int $caseId,
    ) {
    }
}
