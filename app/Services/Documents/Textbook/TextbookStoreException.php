<?php

namespace App\Services\Documents\Textbook;

use RuntimeException;

/** A textbook could not be reviewed or stored. The message is safe to show to the user. */
final class TextbookStoreException extends RuntimeException
{
    /** @param array<string,list<string>> $errors messages by chapter key, for inline display */
    public function __construct(string $message, public readonly array $errors = [], public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
