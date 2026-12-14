<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use RuntimeException;
use Throwable;

/**
 * Structured error returned by the PDF engine or runner, carrying retry classification.
 * Never exposes document content, file paths on protected errors, or PDF passwords.
 */
class PdfEngineException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $safeMessage,
        public readonly int $exitCode = 1,
        public readonly bool $retryable = false,
        public readonly string $category = 'internal',
        public readonly ?array $partialOutputs = null,
        public readonly string $stderrTail = '',
        ?Throwable $previous = null
    ) {
        parent::__construct($safeMessage, $exitCode, $previous);
    }

    public static function userFacingMessage(string $errorCode, string $fallback): string
    {
        return match ($errorCode) {
            'password_protected' => 'This PDF is password-protected and cannot be extracted without unlocking it first.',
            'incorrect_password' => 'The supplied PDF password was incorrect.',
            'corrupted_pdf' => 'The PDF file appears corrupted or damaged and could not be parsed.',
            'invalid_pdf' => 'The uploaded file is not a valid PDF document.',
            'empty_file', 'empty_pdf' => 'The uploaded PDF has no readable pages.',
            'file_too_large' => 'The PDF exceeds the maximum allowed file size for extraction.',
            'too_many_pages' => 'The PDF exceeds the maximum allowed page count for extraction.',
            'cancelled', 'aborted' => 'PDF extraction was cancelled before completion.',
            'timeout', 'open_timeout' => 'PDF extraction timed out while processing the document.',
            'engine_unavailable' => 'The PDF extraction engine is not available on this worker.',
            default => $fallback,
        };
    }
}
