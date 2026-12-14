<?php

namespace App\Services\Documents\Extraction\PdfEngine;

/**
 * Held advisory flock; release() is idempotent and the OS releases it automatically if the worker dies.
 */
class PdfEngineLock
{
    /** @param resource|null $handle */
    public function __construct(
        private $handle,
        public readonly string $path = ''
    ) {
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
        }
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
