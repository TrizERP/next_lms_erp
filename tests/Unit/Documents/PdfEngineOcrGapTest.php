<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Extraction\PdfEngine\PdfEngineRunner;
use PHPUnit\Framework\TestCase;

/**
 * Found on a real 138-page NCERT book: two picture-only pages made the engine report completed_needs_ocr, which was
 * treated as a partial result, so the textbook structure was never built. Textbooks now keep that as a review warning.
 */
class PdfEngineOcrGapTest extends TestCase
{
    public function test_curriculum_default_still_treats_an_ocr_gap_as_partial(): void
    {
        $this->assertTrue(PdfEngineRunner::resolvePartial(true, 'completed_needs_ocr', ['failedPages' => [], 'notProcessedPages' => []], true));
    }

    public function test_textbook_keeps_an_ocr_only_gap_as_a_review_warning(): void
    {
        $this->assertFalse(PdfEngineRunner::resolvePartial(true, 'completed_needs_ocr', ['failedPages' => [], 'notProcessedPages' => [], 'ocrRequiredPages' => [54, 78]], false));
    }

    public function test_textbook_is_still_partial_when_a_page_failed_or_was_skipped(): void
    {
        $this->assertTrue(PdfEngineRunner::resolvePartial(true, 'completed_needs_ocr', ['failedPages' => [9], 'notProcessedPages' => []], false));
        $this->assertTrue(PdfEngineRunner::resolvePartial(true, 'completed_needs_ocr', ['failedPages' => [], 'notProcessedPages' => [120]], false));
    }

    public function test_a_truly_partial_status_is_never_relaxed(): void
    {
        $this->assertTrue(PdfEngineRunner::resolvePartial(true, 'partial', ['failedPages' => [], 'notProcessedPages' => []], false));
        $this->assertFalse(PdfEngineRunner::resolvePartial(false, 'completed', [], false));
    }
}
