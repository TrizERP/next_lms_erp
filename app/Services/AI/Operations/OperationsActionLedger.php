<?php

namespace App\Services\AI\Operations;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The action ledger of the Admission, Transport and Inventory agents: one stored line per thing an agent DID or
 * PREPARED, and one more each time its status changes. It lives in `ai_audit_logs` (event `module.<audit>.action`),
 * so there is no new table, every line is tenant-scoped, and nothing is ever edited — the current state of an action is
 * simply its newest line.
 *
 * Statuses:
 *   completed         the agent finished this itself: it touches no official record and sends nothing (a work item
 *                     queued to a role, a drafted message, a prepared call sheet).
 *   pending_approval  prepared in full but NOT done: it needs a person with authority to approve it first.
 *   approved          an administrator approved it; it is released to the named role to carry out.
 *   rejected          an administrator turned it down; nothing further happens.
 *
 * An action's id is a fingerprint of what it is about, so the same problem found in the next cycle is the same action —
 * it is never created twice, and a decision already made is never asked for again.
 */
class OperationsActionLedger
{
    public const COMPLETED = 'completed';

    public const PENDING = 'pending_approval';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    private function event(string $audit): string
    {
        return 'module.' . $audit . '.action';
    }

    public static function idFor(string $audit, string $type, string $target): string
    {
        return substr(sha1($audit . '|' . $type . '|' . $target), 0, 20);
    }

    /**
     * Every action of the institute at its newest status, newest first.
     *
     * @return array<string, array<string, mixed>> keyed by action id
     */
    public function current(string $audit, int $inst, int $limit = 4000): array
    {
        $out = [];
        $history = [];
        try {
            $rows = DB::table('ai_audit_logs')->where('event_type', $this->event($audit))->where('sub_institute_id', $inst)
                ->orderByDesc('id')->limit($limit)->get(['id', 'payload', 'created_at']);
        } catch (Throwable) {
            return [];
        }
        foreach ($rows as $r) {
            $p = json_decode((string) $r->payload, true);
            if (! is_array($p) || empty($p['action_id'])) {
                continue;
            }
            $id = (string) $p['action_id'];
            $p['_audit_id'] = (int) $r->id;
            $p['_at'] = (string) $r->created_at;
            $history[$id][] = ['status' => $p['status'] ?? '', 'at' => (string) $r->created_at, 'by' => $p['decided_by_name'] ?? ($p['created_by'] ?? ''), 'note' => $p['note'] ?? ''];
            if (! isset($out[$id])) {
                $out[$id] = $p;
            }
        }
        foreach ($out as $id => &$a) {
            $a['history'] = array_reverse($history[$id]);
            $a['first_seen'] = $a['history'][0]['at'] ?? $a['_at'];
        }

        return $out;
    }

    /** Write one ledger line. @param array<string, mixed> $action */
    public function write(string $audit, McpRequestContext $ctx, array $action): ?int
    {
        return app(AiAuditLogger::class)->record($this->event($audit), $ctx, [
            'related_type' => 'action:' . $action['action_id'],
            'outcome' => 'success',
            'message' => '[' . $action['status'] . '] ' . $action['title'],
            'payload' => $action,
        ]);
    }

    /**
     * An administrator's decision on a pending action. Refused unless the action exists for THIS institute and is still
     * pending, so a decision can never be made twice or against another institute's action.
     *
     * @return array{ok: bool, error?: string, action?: array<string, mixed>}
     */
    public function decide(string $audit, McpRequestContext $ctx, int $inst, string $actionId, string $decision, string $note = ''): array
    {
        if (! in_array($decision, ['approve', 'reject'], true)) {
            return ['ok' => false, 'error' => 'The decision must be "approve" or "reject".'];
        }
        $current = $this->current($audit, $inst)[$actionId] ?? null;
        if ($current === null) {
            return ['ok' => false, 'error' => 'No such action for this institute.'];
        }
        if (($current['status'] ?? '') !== self::PENDING) {
            return ['ok' => false, 'error' => 'This action is already ' . str_replace('_', ' ', (string) $current['status']) . '; it cannot be decided again.'];
        }
        $name = '';
        try {
            $name = trim((string) DB::table('tbluser')->where('id', $ctx->userId)->where('sub_institute_id', $inst)->selectRaw("CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) as n")->value('n'));
        } catch (Throwable) {
        }
        $new = array_merge($this->stripMeta($current), [
            'status' => $decision === 'approve' ? self::APPROVED : self::REJECTED,
            'decided_by' => $ctx->userId, 'decided_by_name' => $name !== '' ? $name : 'user #' . $ctx->userId,
            'decided_at' => date('Y-m-d H:i:s'), 'note' => mb_substr(trim($note), 0, 500),
            'result' => $decision === 'approve'
                ? 'Approved. Released to ' . ($current['owner'] ?? 'the responsible person') . ' to carry out; the agent has not changed any record.'
                : 'Rejected. Nothing will be done.',
        ]);
        $this->write($audit, $ctx, $new);

        return ['ok' => true, 'action' => $new];
    }

    /** Counts by status, for the dashboard. */
    public function counts(array $actions): array
    {
        $c = [self::COMPLETED => 0, self::PENDING => 0, self::APPROVED => 0, self::REJECTED => 0];
        foreach ($actions as $a) {
            $c[$a['status']] = ($c[$a['status']] ?? 0) + 1;
        }

        return $c + ['total' => count($actions)];
    }

    public function stripMeta(array $a): array
    {
        unset($a['_audit_id'], $a['_at'], $a['history'], $a['first_seen']);

        return $a;
    }
}
