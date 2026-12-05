<?php

namespace App\Domain\AI\Orchestration;

use Closure;
use Throwable;

/**
 * A request-scoped listener for orchestration progress.
 *
 * The chat stream binds one for the duration of a turn; the chat bridge reports every plan, task, retry, handoff and
 * decision to it, and the stream forwards each as a server-sent event. Nothing is bound outside a streamed turn, so
 * every other caller sees no sink and pays nothing. A listener that throws (a client that hung up) is ignored: progress
 * reporting must never be the reason work fails.
 */
final class OrchestrationEventSink
{
    /** @param Closure(string, array<string, mixed>): void $listener */
    public function __construct(private readonly Closure $listener)
    {
    }

    /** @param array<string, mixed> $payload */
    public function emit(string $event, array $payload): void
    {
        try {
            ($this->listener)($event, $payload);
        } catch (Throwable) {
        }
    }
}
