<?php

namespace App\Services\Documents\Extraction\PdfEngine;

/**
 * Validated extraction output from lms_k12/pdf-engine (Schema 1.2.0).
 */
class PdfExtractionResult
{
    /**
     * @param array<string,mixed> $document   Full decoded Schema 1.2.0 JSON document
     * @param array<string,mixed> $resultEvent Terminal NDJSON event emitted by the CLI
     * @param array<int,array<string,mixed>> $diagnostics Non-fatal runner warnings (e.g. malformed NDJSON lines)
     */
    public function __construct(
        public readonly string $jobId,
        public readonly string $outcome,
        public readonly int $exitCode,
        public readonly bool $isPartial,
        public readonly string $technicalStatus,
        public readonly bool $contentVerified,
        public readonly string $integrityLevel,
        public readonly array $document,
        public readonly string $jsonRaw,
        public readonly ?string $markdown,
        public readonly string $jsonSha256,
        public readonly ?string $markdownSha256,
        public readonly string $inputSha256,
        public readonly array $resultEvent,
        public readonly array $diagnostics = [],
    ) {
    }

    /**
     * Plain selected text assembled across processed pages in reading order,
     * suitable for fulltext search, document classification, and duplicate detection.
     */
    public function selectedText(): string
    {
        $chunks = [];
        foreach ((array) ($this->document['pages'] ?? []) as $page) {
            if (($page['status'] ?? '') !== 'ok') {
                continue;
            }
            $text = trim((string) ($page['selected']['text'] ?? $page['text'] ?? ''));
            if ($text !== '') {
                $chunks[] = $text;
            }
        }

        return trim(implode("\n\n", $chunks));
    }

    public function usedOcr(): bool
    {
        return !empty($this->document['ocr']['pages']);
    }

    /** @return array<string,mixed> */
    public function summaryMetadata(): array
    {
        $stats = (array) ($this->document['stats'] ?? []);
        $integrity = (array) ($this->document['integrity'] ?? []);
        $quality = (array) ($this->document['quality'] ?? []);
        $ocr = (array) ($this->document['ocr'] ?? []);
        $job = (array) ($this->document['job'] ?? []);

        return [
            'job_id' => $this->jobId,
            'outcome' => $this->outcome,
            'exit_code' => $this->exitCode,
            'is_partial' => $this->isPartial,
            'schema_name' => $this->document['schema']['name'] ?? null,
            'schema_version' => $this->document['schema']['version'] ?? null,
            'engine_name' => $this->document['engine']['name'] ?? null,
            'engine_version' => $this->document['engine']['version'] ?? null,
            'technical_status' => $this->technicalStatus,
            'content_verified' => $this->contentVerified,
            'integrity_level' => $this->integrityLevel,
            'integrity_summary' => $integrity,
            'total_pages' => (int) ($stats['totalPages'] ?? 0),
            'processed_pages' => (int) ($stats['processedPages'] ?? 0),
            'failed_pages' => array_values((array) ($stats['failedPages'] ?? [])),
            'not_processed_pages' => array_values((array) ($stats['notProcessedPages'] ?? [])),
            'ocr_pages' => array_values((array) ($stats['ocrPages'] ?? ($ocr['pages'] ?? []))),
            'review_required_pages' => array_values((array) ($stats['reviewRequiredPages'] ?? [])),
            'review_regions_count' => count((array) ($integrity['reviewRegions'] ?? [])),
            'unresolved_count' => count((array) ($integrity['unresolved'] ?? [])),
            'tables_count' => (int) ($stats['tables'] ?? 0),
            'logical_tables_count' => count((array) ($this->document['logicalTables'] ?? [])),
            'paragraph_links_count' => count((array) ($this->document['paragraphLinks'] ?? [])),
            'warnings_count' => count((array) ($this->document['warnings'] ?? [])),
            'language_guess' => array_values((array) ($quality['languageGuess'] ?? [])),
            'ocr_languages' => array_values((array) ($ocr['languages'] ?? [])),
            'source_sha256' => $this->document['source']['sha256'] ?? $this->inputSha256,
            'resources' => (array) ($job['resources'] ?? ($this->resultEvent['resources'] ?? [])),
        ];
    }
}
