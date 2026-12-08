<?php

namespace App\Services\VideoGeneration;

/** A held flock; release() is idempotent and the OS releases it anyway when the process ends. */
class RenderLock
{
    /** @param resource|null $handle */
    public function __construct(private $handle)
    {
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
        }
        $this->handle = null;
    }
}
