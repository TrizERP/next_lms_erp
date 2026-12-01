<?php

namespace App\Services\Queue;

/**
 * Who a generation run is: everything the tracker needs to find or (if it is missing) create its row. Built by the job itself, so a
 * run whose row was never written (a job queued before tracking existed, or a tracking failure) is repaired by the next update.
 */
final class RunContext
{
    public function __construct(
        public readonly string $runId,
        /** document | presentation */
        public readonly string $type,
        public readonly int $tenant,
        public readonly ?int $chapter,
        /** The document kind; null for a presentation. */
        public readonly ?string $entityKind,
        public readonly ?string $queue = null,
        public readonly ?string $connection = null,
    ) {
    }
}
