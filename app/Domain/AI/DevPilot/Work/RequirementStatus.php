<?php

namespace App\Domain\AI\DevPilot\Work;

/** Where a requirement is on its way from intake to done. Moves only along the edges in `next()`. */
enum RequirementStatus: string
{
    case Draft = 'draft';
    case Analysing = 'analysing';
    case NeedsClarification = 'needs_clarification';
    case Analysed = 'analysed';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    /** @return array<int, self> */
    public function next(): array
    {
        return match ($this) {
            // An analysis that fails outright goes back to draft so it can be retried.
            self::Draft => [self::Analysing, self::Cancelled],
            self::Analysing => [self::NeedsClarification, self::Analysed, self::Draft, self::Cancelled],
            self::NeedsClarification => [self::Analysing, self::Cancelled],
            self::Analysed => [self::AwaitingApproval, self::Approved, self::Analysing, self::Cancelled],
            self::AwaitingApproval => [self::Approved, self::Rejected, self::Cancelled],
            self::Rejected => [self::Analysing, self::Cancelled],
            self::Approved => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Done, self::Cancelled],
            self::Done, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function isTerminal(): bool
    {
        return $this->next() === [];
    }

    /** States from which an analysis may be (re)started. */
    public function canStartAnalysis(): bool
    {
        return $this->canMoveTo(self::Analysing);
    }
}
