<?php

namespace App\Domain\AI\Support;

use Throwable;

/**
 * For provider clients whose `json()` swallows a failure and returns null (a contract callers rely on).
 *
 * The exception is kept here so the fallback chain can tell "the provider failed (429, 402, 5xx, refused key)" from "the provider
 * answered but gave nothing usable", record the real reason, and let the provider governor open its circuit. `json()` itself still
 * returns null exactly as before; nothing that calls a client directly sees a difference.
 */
trait RemembersSwallowedFailure
{
    private ?Throwable $swallowedFailure = null;

    /** The failure the last `json()` call swallowed, or null when it did not fail. */
    public function lastFailure(): ?Throwable
    {
        return $this->swallowedFailure;
    }

    private function forgetFailure(): void
    {
        $this->swallowedFailure = null;
    }

    private function rememberFailure(Throwable $failure): void
    {
        $this->swallowedFailure = $failure;
    }
}
