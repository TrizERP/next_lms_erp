<?php

namespace App\Domain\SharedContext;

use InvalidArgumentException;

/**
 * A declined context assembly.
 *
 * Carries a reason and nothing else -- never a partial ContextObject. Per
 * docs/context-graph/CONTEXT_LAYER_DESIGN.md §5: "Rejected carries a reason
 * (unauthorized, ambiguous_scope, not_found) and nothing else." The three
 * reasons intentionally do not distinguish "exists but you can't see it"
 * from "doesn't exist" -- same discipline PalApiAuth and ContextGraphController
 * already apply (no 403-vs-404 leak of a record's existence).
 */
final class Rejected
{
    public const UNAUTHORIZED = 'unauthorized';

    public const AMBIGUOUS_SCOPE = 'ambiguous_scope';

    public const NOT_FOUND = 'not_found';

    private const VALID_REASONS = [self::UNAUTHORIZED, self::AMBIGUOUS_SCOPE, self::NOT_FOUND];

    public readonly string $reason;

    public function __construct(string $reason)
    {
        if (! in_array($reason, self::VALID_REASONS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Rejected reason must be one of [%s], got "%s".',
                implode(', ', self::VALID_REASONS),
                $reason
            ));
        }

        $this->reason = $reason;
    }
}
