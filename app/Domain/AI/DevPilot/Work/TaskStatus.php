<?php

namespace App\Domain\AI\DevPilot\Work;

/** Where a task is. Moves only along the edges in `next()`; everything else is a 409. */
enum TaskStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Assigned = 'assigned';
    case Running = 'running';
    case AwaitingApproval = 'awaiting_approval';
    case Blocked = 'blocked';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return array<int, self> */
    public function next(): array
    {
        return match ($this) {
            self::Pending => [self::Ready, self::Blocked, self::Cancelled],
            self::Ready => [self::Assigned, self::Pending, self::Blocked, self::Cancelled],
            self::Assigned => [self::Running, self::Ready, self::Blocked, self::Cancelled],
            self::Running => [self::Completed, self::Failed, self::AwaitingApproval, self::Cancelled],
            // A rejected approval blocks the task; an approved one lets the same attempt continue.
            self::AwaitingApproval => [self::Running, self::Blocked, self::Failed, self::Cancelled],
            self::Blocked => [self::Ready, self::Pending, self::Cancelled],
            self::Failed => [self::Ready, self::Cancelled],
            self::Completed, self::Cancelled => [],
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

    /** A task in one of these may still have its definition, dependencies or assignment changed. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Pending, self::Ready, self::Assigned, self::Blocked, self::Failed], true);
    }
}
