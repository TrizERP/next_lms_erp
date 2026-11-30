<?php

namespace App\Services\Fees;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Mcp\FeesReminderService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Agent 4 — the part of the Fees automation that actually contacts families.
 *
 * It owns four things, and nothing else:
 *
 *   1. WHICH CHANNELS ARE ON for an institute (email / sms / whatsapp), chosen by an administrator.
 *   2. THE APPROVAL of one exact batch. An approval is bound to a fingerprint of the batch the
 *      administrator reviewed: the students, every amount, the deadline, the wording and the channels.
 *      A list that differs in any way is a different batch and has no approval.
 *   3. THE DELIVERY of an approved batch, channel by channel, through `FeesReminderService::send()`.
 *      That is the existing LMS reminder sender — the institute's own mailer, SMS gateway
 *      (`sms_api_details`) and WhatsApp configuration — so nothing here talks to a provider itself.
 *      `send()` re-reads the fee ledger and refuses if the batch no longer matches its fingerprint.
 *   4. THE RECORD. Every approval, delivery and cycle summary is one row in `ai_audit_logs`, the ledger
 *      every other module's history already uses. Per-recipient rows are written by `send()` itself.
 *      No new table, no cache, no JSON file holds a business result.
 *
 * WHAT "SENT" MEANS. A provider that ACCEPTS a message has not delivered it. This class reports
 * `accepted` for that, and reports delivery only from the provider's own later receipt, which the
 * reminder service reads back (SMS delivery reports, WhatsApp receipts). A mail server gives none, so
 * email is never reported as delivered.
 *
 * NO DOUBLE SENDS. Delivery runs `send()` with `strict_dedupe`: a student who already has an accepted
 * reminder for the same channel and deadline is skipped however long ago it was, so a retried cycle, a
 * restart, or a second approval of the same list cannot message anyone twice. An approval is consumed
 * by the delivery that ran it.
 */
class FeesReminderDeliveryService
{
    public const SETTINGS_EVENT = 'module.fees.reminder_settings';

    public const APPROVAL_EVENT = 'module.fees.reminder_approval';

    public const DELIVERY_EVENT = 'module.fees.reminder_delivery';

    public const CYCLE_EVENT = 'module.fees.pipeline_final';

    /** An approval is for the batch seen at the time; a day later nobody remembers what it covered. */
    public const APPROVAL_TTL_HOURS = 24;

    /** Attempts per channel for the recipients whose only problem is an unreachable provider. */
    public const MAX_ATTEMPTS = 3;

    /** Until an administrator turns more on, only the channel that needs no provider account is enabled. */
    public const DEFAULT_CHANNELS = ['email'];

    public function __construct(
        private readonly AiAuditLogger $audit,
        private readonly FeesReminderService $reminders,
    ) {
    }

    // ───────────────────────────── channels ─────────────────────────────

    /**
     * @return array{channels: array<int,string>, explicit: bool, updated_at: ?string, updated_by: ?array}
     */
    public function settings(int $inst): array
    {
        $row = $this->latest(self::SETTINGS_EVENT, $inst);
        if (! $row) {
            return ['channels' => self::DEFAULT_CHANNELS, 'explicit' => false, 'updated_at' => null, 'updated_by' => null];
        }

        $p = $this->payload($row);

        return [
            'channels' => array_values(array_intersect(FeesReminderService::CHANNELS, (array) ($p['channels'] ?? []))),
            'explicit' => true,
            'updated_at' => (string) $row->created_at,
            'updated_by' => $p['updated_by'] ?? null,
        ];
    }

    /** @param array<int,string> $channels */
    public function saveSettings(McpRequestContext $ctx, array $channels): array
    {
        $clean = array_values(array_intersect(FeesReminderService::CHANNELS, array_map('strtolower', array_map('strval', $channels))));

        $this->audit->record(self::SETTINGS_EVENT, $ctx, [
            'subject_entity_key' => 'institute',
            'subject_id' => $ctx->selectedInstituteId,
            'outcome' => 'success',
            'message' => 'Fee reminder channels set to: ' . ($clean === [] ? 'none' : implode(', ', $clean)) . '.',
            'payload' => ['channels' => $clean, 'updated_by' => ['id' => $ctx->userId, 'role' => $ctx->role]],
        ]);

        return $this->settings($ctx->selectedInstituteId);
    }

    // ───────────────────────────── approval ─────────────────────────────

    /**
     * One fingerprint for the whole payload: every channel's own fingerprint, which already covers the
     * students, amounts, deadline, wording and (for SMS / WhatsApp) the saved template.
     *
     * @param array<string,string> $channelFingerprints channel => fingerprint
     */
    public function payloadFingerprint(array $channelFingerprints): string
    {
        ksort($channelFingerprints);

        return hash('sha256', json_encode($channelFingerprints));
    }

    /**
     * Record that an administrator approved exactly this batch.
     *
     * @param array<string,array<string,mixed>> $channels channel => ['fingerprint','recipient_ids','recipient_count','total_outstanding','deadline']
     */
    public function recordApproval(McpRequestContext $ctx, string $runId, string $payloadFingerprint, array $channels): ?int
    {
        return $this->audit->record(self::APPROVAL_EVENT, $ctx, [
            'subject_entity_key' => 'institute',
            'subject_id' => $ctx->selectedInstituteId,
            'outcome' => 'success',
            'message' => sprintf('Fee reminders approved for %s.', implode(', ', array_keys($channels))),
            'payload' => [
                'payload_fingerprint' => $payloadFingerprint,
                'run_id' => $runId,
                'channels' => $channels,
                'approved_by' => ['id' => $ctx->userId, 'role' => $ctx->role],
                'expires_at' => Carbon::now()->addHours(self::APPROVAL_TTL_HOURS)->toIso8601String(),
            ],
        ]);
    }

    /**
     * Where this exact batch stands: none | approved | consumed | expired.
     *
     * @return array{state: string, approval: ?array<string,mixed>}
     */
    public function approvalState(int $inst, string $payloadFingerprint): array
    {
        $fp = preg_replace('/[^a-f0-9]/', '', $payloadFingerprint);
        if ($fp === '' || ! Schema::hasTable('ai_audit_logs')) {
            return ['state' => 'none', 'approval' => null];
        }

        $row = DB::table('ai_audit_logs')
            ->where('event_type', self::APPROVAL_EVENT)
            ->where('sub_institute_id', $inst)
            ->where('payload', 'like', '%"payload_fingerprint":"' . $fp . '"%')
            ->orderByDesc('id')
            ->first();

        if (! $row) {
            return ['state' => 'none', 'approval' => null];
        }

        $p = $this->payload($row);
        $approval = [
            'id' => (int) $row->id,
            'run_id' => $p['run_id'] ?? null,
            'approved_at' => (string) $row->created_at,
            'approved_by' => $p['approved_by'] ?? null,
            'expires_at' => $p['expires_at'] ?? null,
            'channels' => $p['channels'] ?? [],
        ];

        if ($this->consumed((int) $row->id, $inst)) {
            return ['state' => 'consumed', 'approval' => $approval];
        }

        if (! empty($p['expires_at']) && Carbon::parse($p['expires_at'])->isPast()) {
            return ['state' => 'expired', 'approval' => $approval];
        }

        return ['state' => 'approved', 'approval' => $approval];
    }

    private function consumed(int $approvalId, int $inst): bool
    {
        return DB::table('ai_audit_logs')
            ->where('event_type', self::DELIVERY_EVENT)
            ->where('sub_institute_id', $inst)
            ->whereRaw("payload REGEXP ?", ['"approval_id":' . $approvalId . '[,}]'])
            ->where('payload', 'like', '%"final":true%')
            ->exists();
    }

    // ───────────────────────────── delivery ─────────────────────────────

    /**
     * Deliver an approved batch. Nothing is attempted for a channel whose current list no longer matches
     * what was approved, that is switched off, or once `$shouldContinue` says the automation was stopped.
     *
     * @param array{id:int,channels:array<string,array<string,mixed>>} $approval
     * @param array<string,array<string,mixed>> $previews   channel => current preview (from this cycle's Agent 3)
     * @param array<string,array<string,mixed>> $arguments  channel => the arguments that produced that preview
     * @param array{run_id?:string,cycle_id?:string,should_continue?:callable,pause?:callable} $options
     * @return array<string,mixed>
     */
    public function deliver(McpRequestContext $ctx, array $approval, array $previews, array $arguments, array $options = []): array
    {
        $inst = $ctx->selectedInstituteId;
        $enabled = $this->settings($inst)['channels'];
        $should = $options['should_continue'] ?? static fn (): bool => true;
        $pause = $options['pause'] ?? static function (): void {
            sleep(2);
        };

        $startedAt = Carbon::now();
        $channels = [];
        $cancelled = false;

        foreach ($approval['channels'] as $channel => $approved) {
            if (! $should()) {
                $cancelled = true;
                $channels[$channel] = $this->channelResult($channel, 'cancelled', 'Automation was stopped before this channel started; nothing was sent on it.');

                continue;
            }

            if (! in_array($channel, $enabled, true)) {
                $channels[$channel] = $this->channelResult($channel, 'disabled', 'This channel is switched off for the institute, so nothing was sent on it.');

                continue;
            }

            $current = $previews[$channel]['data'] ?? [];
            if (empty($current['fingerprint']) || ! hash_equals((string) ($approved['fingerprint'] ?? ''), (string) $current['fingerprint'])) {
                $channels[$channel] = $this->channelResult($channel, 'changed', 'The list, an amount, the deadline or the wording changed since it was approved. Nothing was sent; it needs a fresh approval.');

                continue;
            }

            $channels[$channel] = $this->deliverChannel($ctx, $channel, (string) $approved['fingerprint'], $arguments[$channel] ?? [], $should, $pause);
            if ($channels[$channel]['status'] === 'cancelled') {
                $cancelled = true;
            }
        }

        $totals = ['accepted' => 0, 'failed' => 0, 'skipped' => 0, 'retryable_pending' => 0, 'attempts' => 0];
        foreach ($channels as $c) {
            foreach (array_keys($totals) as $k) {
                $totals[$k] += (int) ($c[$k] ?? 0);
            }
        }

        $unsent = array_filter($channels, static fn ($c) => in_array($c['status'] ?? '', ['refused', 'changed', 'disabled'], true));

        $status = match (true) {
            $cancelled => 'cancelled',
            $totals['accepted'] === 0 && $totals['failed'] === 0 && $totals['skipped'] === 0 && $unsent !== [] => 'not_sent',
            $totals['accepted'] === 0 && $totals['failed'] === 0 && $totals['skipped'] === 0 => 'nothing_to_send',
            $totals['accepted'] === 0 && $totals['failed'] === 0 => 'already_sent',
            $totals['accepted'] === 0 => 'failed',
            $totals['failed'] > 0 || $totals['retryable_pending'] > 0 => 'partial',
            default => 'completed',
        };

        // A stopped run, or one the sender refused outright (for example the ledger could not be read), did not
        // deliver the batch, so its approval stays usable: strict de-duplication protects whoever was already told.
        // Every other outcome consumes it.
        $pendingRetry = [];
        foreach ($channels as $ch => $c) {
            if (! empty($c['pending_student_ids'])) {
                $pendingRetry[$ch] = ['student_ids' => $c['pending_student_ids'], 'arguments' => $arguments[$ch] ?? []];
            }
        }
        // Recipients the provider could not be reached for stay pending: the approval stays open, and a later
        // cycle retries exactly those (everyone already accepted is protected by strict de-duplication).
        $final = ! in_array($status, ['cancelled', 'not_sent'], true) && $pendingRetry === [];

        $eventId = $this->audit->record(self::DELIVERY_EVENT, $ctx, [
            'subject_entity_key' => 'institute',
            'subject_id' => $inst,
            'outcome' => in_array($status, ['completed', 'nothing_to_send', 'already_sent'], true) ? 'success' : ($status === 'partial' ? 'partial' : 'failure'),
            'message' => sprintf('Fee reminder delivery %s: %d accepted, %d failed, %d skipped.', $status, $totals['accepted'], $totals['failed'], $totals['skipped']),
            'duration_ms' => (int) $startedAt->diffInMilliseconds(Carbon::now()),
            'payload' => [
                'approval_id' => (int) $approval['id'],
                'run_id' => $options['run_id'] ?? null,
                'cycle_id' => $options['cycle_id'] ?? ($options['run_id'] ?? null),
                'status' => $status,
                'final' => $final,
                'pending_retry' => $pendingRetry,
                'retry_of' => $options['retry_of'] ?? null,
                'started_at' => $startedAt->toIso8601String(),
                'finished_at' => Carbon::now()->toIso8601String(),
                'totals' => $totals,
                'channels' => $channels,
            ],
        ]);

        return [
            'status' => $status,
            'final' => $final,
            'totals' => $totals,
            'channels' => $channels,
            'delivery_event_id' => $eventId,
        ];
    }

    /**
     * Retry what an approved delivery could not reach because a provider was unavailable.
     *
     * Looks at open approvals (inside their 24 hours, not consumed) whose latest delivery left recipients pending,
     * and tries exactly those recipients again. It never widens the batch: only students the approval covered and
     * that were not yet accepted, with the same amounts, deadline and wording.
     *
     * @param array{should_continue?:callable,pause?:callable} $options
     * @return array<string,mixed>|null null when nothing is pending
     */
    public function retryPending(McpRequestContext $ctx, array $options = []): ?array
    {
        $inst = $ctx->selectedInstituteId;
        if (! Schema::hasTable('ai_audit_logs')) {
            return null;
        }

        $enabled = $this->settings($inst)['channels'];
        $should = $options['should_continue'] ?? static fn (): bool => true;
        $pause = $options['pause'] ?? static function (): void {
            sleep(2);
        };

        $latestByApproval = [];
        foreach (DB::table('ai_audit_logs')
            ->where('event_type', self::DELIVERY_EVENT)
            ->where('sub_institute_id', $inst)
            ->where('created_at', '>=', Carbon::now()->subHours(self::APPROVAL_TTL_HOURS))
            ->orderBy('id')
            ->get() as $row) {
            $p = $this->payload($row);
            if (isset($p['approval_id'])) {
                $latestByApproval[(int) $p['approval_id']] = $p; // the newest event per approval decides
            }
        }

        $channelsOut = [];
        $totals = ['accepted' => 0, 'failed' => 0, 'skipped' => 0, 'retryable_pending' => 0, 'attempts' => 0];
        $touched = false;

        foreach ($latestByApproval as $approvalId => $p) {
            if (! empty($p['final']) || empty($p['pending_retry'])) {
                continue;
            }
            $approvalRow = DB::table('ai_audit_logs')->where('id', $approvalId)->where('sub_institute_id', $inst)->first();
            $ap = $approvalRow ? $this->payload($approvalRow) : [];
            if (! $approvalRow || (! empty($ap['expires_at']) && Carbon::parse($ap['expires_at'])->isPast()) || $this->consumed($approvalId, $inst)) {
                continue;
            }

            $result = ['id' => $approvalId, 'channels' => []];
            foreach ($p['pending_retry'] as $channel => $pending) {
                if (! $should()) {
                    break;
                }
                $approvedIds = array_map('intval', (array) ($ap['channels'][$channel]['recipient_ids'] ?? []));
                // Only students the approval covered: the retry can narrow the batch, never widen it.
                $ids = array_values(array_intersect(array_map('intval', (array) ($pending['student_ids'] ?? [])), $approvedIds));
                if ($ids === [] || ! in_array($channel, $enabled, true)) {
                    continue;
                }
                $result['channels'][$channel] = $this->deliverChannel($ctx, $channel, (string) ($ap['channels'][$channel]['fingerprint'] ?? ''), (array) ($pending['arguments'] ?? []), $should, $pause, $ids);
            }
            if ($result['channels'] === []) {
                continue;
            }

            $touched = true;

            $sub = ['accepted' => 0, 'failed' => 0, 'skipped' => 0, 'retryable_pending' => 0, 'attempts' => 0];
            foreach ($result['channels'] as $ch => $c) {
                foreach (array_keys($sub) as $k) {
                    $sub[$k] += (int) ($c[$k] ?? 0);
                    $totals[$k] += (int) ($c[$k] ?? 0);
                }
                $channelsOut['retry:' . $ch] = $c;
            }

            $pendingNow = [];
            foreach ($result['channels'] as $ch => $c) {
                if (! empty($c['pending_student_ids'])) {
                    $pendingNow[$ch] = ['student_ids' => $c['pending_student_ids'], 'arguments' => $p['pending_retry'][$ch]['arguments'] ?? []];
                }
            }
            $this->audit->record(self::DELIVERY_EVENT, $ctx, [
                'subject_entity_key' => 'institute',
                'subject_id' => $inst,
                'outcome' => $sub['failed'] > 0 ? 'partial' : 'success',
                'message' => sprintf('Fee reminder retry: %d accepted, %d still failing.', $sub['accepted'], $sub['failed']),
                'payload' => [
                    'approval_id' => $approvalId,
                    'run_id' => $options['run_id'] ?? null,
                    'status' => $pendingNow === [] ? 'completed' : 'partial',
                    'final' => $pendingNow === [],
                    'pending_retry' => $pendingNow,
                    'retry_of' => true,
                    'finished_at' => Carbon::now()->toIso8601String(),
                    'totals' => $sub,
                    'channels' => $result['channels'],
                ],
            ]);
        }

        return $touched ? ['totals' => $totals, 'channels' => $channelsOut] : null;
    }

    /**
     * One channel: send, then retry only the recipients whose failure was the provider being unreachable.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    private function deliverChannel(McpRequestContext $ctx, string $channel, string $fingerprint, array $arguments, callable $should, callable $pause, ?array $onlyStudentIds = null): array
    {
        $attempts = [];
        $latest = [];
        // A retry of recipients still pending starts from that subset; a first delivery starts from the whole batch.
        $retry = $onlyStudentIds;
        $cancelled = false;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                if (! $should()) {
                    $cancelled = true;
                    break;
                }
                $pause();
            }

            $args = $arguments + ['channel' => $channel];
            $args['strict_dedupe'] = true;
            $useFingerprint = $fingerprint;

            if ($retry !== null) {
                // The subset is still inside what was approved: same students, same amounts, same wording.
                $args['student_ids'] = $retry;
                $preview = $this->reminders->preview($ctx, $args);
                $useFingerprint = (string) ($preview['data']['fingerprint'] ?? '');
                if ($useFingerprint === '') {
                    break;
                }
            }

            $result = $this->reminders->send($ctx, $args, $useFingerprint);
            // A batch where nothing was accepted comes back as a failure, with its rows under error.details.
            $data = $result['data'] ?? ($result['error']['details'] ?? []);
            $rows = is_array($data['results'] ?? null) ? $data['results'] : [];

            foreach ($rows as $row) {
                $id = (int) $row['student_id'];
                // A recipient already accepted on an earlier attempt stays accepted.
                if (($latest[$id]['status'] ?? null) !== 'sent') {
                    $latest[$id] = $row;
                }
            }

            $attempts[] = [
                'attempt' => $attempt,
                'at' => Carbon::now()->toIso8601String(),
                'accepted' => (int) ($data['sent'] ?? 0),
                'failed' => (int) ($data['failed'] ?? 0),
                'skipped' => (int) ($data['skipped'] ?? 0),
                'reference' => $data['reference'] ?? null,
                'message' => (string) ($result['message'] ?? ''),
                'refused' => $rows === [] ? ($result['error']['code'] ?? 'refused') : null,
            ];

            $retry = array_values(array_map(
                static fn (array $r) => (int) $r['student_id'],
                array_filter($rows, static fn (array $r) => $r['status'] === 'failed' && ! empty($r['retryable']))
            ));
            if ($retry === []) {
                break;
            }
        }

        $accepted = count(array_filter($latest, static fn (array $r) => $r['status'] === 'sent'));
        $failed = count(array_filter($latest, static fn (array $r) => $r['status'] === 'failed'));
        $skipped = count(array_filter($latest, static fn (array $r) => $r['status'] === 'skipped'));
        $pending = count(array_filter($latest, static fn (array $r) => $r['status'] === 'failed' && ! empty($r['retryable'])));
        $refused = $attempts !== [] && $latest === [] ? ($attempts[count($attempts) - 1]['message'] ?: 'The sender refused the batch.') : null;

        $status = match (true) {
            $cancelled => 'cancelled',
            $refused !== null => 'refused',
            $accepted === 0 && $failed > 0 => 'failed',
            $failed > 0 => 'partial',
            $accepted === 0 && $skipped > 0 => 'already_sent',
            default => 'completed',
        };

        // array_merge, not `+`: the computed counts must override channelResult()'s zero defaults.
        return array_merge($this->channelResult($channel, $status, $refused ?? $this->channelSentence($channel, $accepted, $failed, $skipped)), [
            'accepted' => $accepted,
            'failed' => $failed,
            'skipped' => $skipped,
            'retryable_pending' => $pending,
            'attempts' => count($attempts),
            'attempt_log' => $attempts,
            'references' => array_values(array_unique(array_filter(array_column($attempts, 'reference')))),
            'pending_student_ids' => array_values(array_map(static fn (array $r) => (int) $r['student_id'], array_filter($latest, static fn (array $r) => $r['status'] === 'failed' && ! empty($r['retryable'])))),
            'recipients' => array_values(array_map(static fn (array $r) => [
                'student_id' => $r['student_id'],
                'name' => $r['name'],
                'outstanding' => $r['outstanding'],
                'status' => $r['status'] === 'sent' ? 'accepted' : $r['status'],
                'detail' => $r['detail'],
                'retryable' => ! empty($r['retryable']),
            ], $latest)),
        ]);
    }

    private function channelSentence(string $channel, int $accepted, int $failed, int $skipped): string
    {
        return sprintf(
            '%d accepted by the %s provider, %d failed, %d skipped. Accepted is not delivered: delivery is shown only where the provider reports it.',
            $accepted,
            $channel === 'email' ? 'mail' : $channel,
            $failed,
            $skipped
        );
    }

    /** @return array<string,mixed> */
    private function channelResult(string $channel, string $status, string $message): array
    {
        return [
            'channel' => $channel,
            'status' => $status,
            'message' => $message,
            'accepted' => 0,
            'failed' => 0,
            'skipped' => 0,
            'retryable_pending' => 0,
            'attempts' => 0,
        ];
    }

    /**
     * What the providers themselves have reported about these sends: delivered / read only where a receipt
     * exists. Everything accepted but not yet confirmed is `pending` or `unknown`, never delivered.
     *
     * @param array<int,string> $references send references (FR-…) from a delivery
     * @return array<string,int>
     */
    public function confirmation(McpRequestContext $ctx, array $references): array
    {
        $total = ['confirmed_delivered' => 0, 'read' => 0, 'pending' => 0, 'not_confirmed' => 0, 'unknown' => 0, 'not_delivered' => 0];

        foreach (array_unique($references) as $reference) {
            try {
                $h = $this->reminders->history($ctx, ['batch' => (string) $reference, 'limit' => 200]);
            } catch (Throwable) {
                continue;
            }
            foreach (array_keys($total) as $k) {
                $total[$k] += (int) ($h['data']['delivery'][$k] ?? 0);
            }
        }

        return $total;
    }

    // ───────────────────────────── history ─────────────────────────────

    /**
     * Delivery batches (newest first) and the per-student reminder rows behind them, with the provider's
     * own delivery status where one exists.
     *
     * @return array<string,mixed>
     */
    public function history(McpRequestContext $ctx, int $limit = 20): array
    {
        $inst = $ctx->selectedInstituteId;
        $limit = min(max($limit, 1), 100);

        $batches = [];
        $approvals = [];

        if (Schema::hasTable('ai_audit_logs')) {
            foreach (DB::table('ai_audit_logs')->where('event_type', self::DELIVERY_EVENT)->where('sub_institute_id', $inst)->orderByDesc('id')->limit($limit)->get() as $row) {
                $p = $this->payload($row);
                $batches[] = ['id' => (int) $row->id, 'at' => (string) $row->created_at, 'by' => $row->actor_id] + $p;
            }

            foreach (DB::table('ai_audit_logs')->where('event_type', self::APPROVAL_EVENT)->where('sub_institute_id', $inst)->orderByDesc('id')->limit($limit)->get() as $row) {
                $p = $this->payload($row);
                $approvals[] = ['id' => (int) $row->id, 'at' => (string) $row->created_at, 'approved_by' => $p['approved_by'] ?? null, 'channels' => array_map(static fn ($c) => [
                    'recipient_count' => $c['recipient_count'] ?? null, 'total_outstanding' => $c['total_outstanding'] ?? null,
                ], (array) ($p['channels'] ?? [])), 'expires_at' => $p['expires_at'] ?? null];
            }
        }

        $students = $this->reminders->history($ctx, ['limit' => 100]);

        return [
            'settings' => $this->settings($inst),
            'batches' => $batches,
            'approvals' => $approvals,
            'student_history' => $students['data']['reminders'] ?? [],
            'student_history_totals' => [
                'accepted' => $students['data']['accepted'] ?? 0,
                'failed' => $students['data']['failed'] ?? 0,
                'skipped' => $students['data']['skipped'] ?? 0,
                'delivery' => $students['data']['delivery'] ?? [],
            ],
            'rule' => $students['data']['rule'] ?? null,
        ];
    }

    // ───────────────────────────── cycle summary ─────────────────────────────

    /**
     * Keep one cycle's final summary, once. A retried request for a cycle already on record returns the
     * row that is there instead of writing a second.
     *
     * @param array<string,mixed> $summary
     */
    public function recordCycle(McpRequestContext $ctx, string $runId, array $summary): ?int
    {
        $inst = $ctx->selectedInstituteId;
        $existing = $this->cycleId($inst, $runId);
        if ($existing !== null) {
            return $existing;
        }

        return $this->audit->record(self::CYCLE_EVENT, $ctx, [
            'subject_entity_key' => 'institute',
            'subject_id' => $inst,
            'related_type' => 'pipeline_run',
            'outcome' => 'success',
            'message' => (string) ($summary['headline'] ?? 'Fees automation cycle'),
            'payload' => ['pipeline_run_id' => $runId, 'summary' => $summary],
        ]);
    }

    private function cycleId(int $inst, string $runId): ?int
    {
        $rid = preg_replace('/[^a-f0-9-]/', '', $runId);
        if ($rid === '' || ! Schema::hasTable('ai_audit_logs')) {
            return null;
        }

        $id = DB::table('ai_audit_logs')
            ->where('event_type', self::CYCLE_EVENT)
            ->where('sub_institute_id', $inst)
            ->where('payload', 'like', '%"pipeline_run_id":"' . $rid . '"%')
            ->orderBy('id')
            ->value('id');

        return $id ? (int) $id : null;
    }

    /** @return array<int,array<string,mixed>> */
    public function cycles(int $inst, int $limit = 10): array
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return [];
        }

        return DB::table('ai_audit_logs')
            ->where('event_type', self::CYCLE_EVENT)
            ->where('sub_institute_id', $inst)
            ->orderByDesc('id')
            ->limit(min(max($limit, 1), 50))
            ->get()
            ->map(fn ($row) => ['id' => (int) $row->id, 'at' => (string) $row->created_at, 'started_by' => $row->actor_id] + $this->payload($row))
            ->all();
    }

    // ───────────────────────────── per-run reporting ─────────────────────────────

    /**
     * Each recent cycle with the figures an administrator asks for: processed, eligible, drafted, approved, sent
     * (accepted by a provider), confirmed delivered, failed, pending retry. Everything is counted from stored events;
     * "confirmed delivered" is whatever the providers themselves have reported, and is null when nothing was sent.
     *
     * @return array<int,array<string,mixed>>
     */
    public function runs(McpRequestContext $ctx, int $limit = 8): array
    {
        $inst = $ctx->selectedInstituteId;
        $out = [];

        foreach ($this->cycles($inst, $limit) as $i => $cycle) {
            $runId = (string) ($cycle['pipeline_run_id'] ?? '');
            $s = (array) ($cycle['summary'] ?? []);
            $a = $this->approvalAggregate($inst, $runId);

            $confirmed = null;
            if ($a['references'] !== [] && $i < 3) {
                // Reading delivery receipts can call the SMS provider, so it is cached briefly and limited to the latest runs.
                $confirmed = (int) \Illuminate\Support\Facades\Cache::remember(
                    'fees_run_confirm:' . $inst . ':' . $runId,
                    60,
                    fn () => $this->confirmation($ctx, $a['references'])['confirmed_delivered']
                );
            }

            $out[] = [
                'run_id' => $runId,
                'at' => $cycle['at'],
                'headline' => $s['headline'] ?? null,
                'outcome' => $s['outcome'] ?? null,
                'agents' => $s['agents'] ?? [],
                'students_processed' => (int) ($s['students_analysed'] ?? 0),
                'students_eligible' => (int) ($s['eligible_recipients'] ?? 0),
                'students_excluded' => (int) ($s['excluded_students'] ?? 0),
                'reminders_drafted' => (int) ($s['reminders_drafted'] ?? 0),
                'reminders_approved' => $a['approved'],
                'reminders_sent' => $a['accepted'],
                'reminders_delivered_confirmed' => $confirmed,
                'reminders_failed' => $a['failed'],
                'reminders_pending_retry' => $a['pending'],
                'reminders_skipped' => $a['skipped'],
                'reminders_rejected' => $a['rejected'],
                'awaiting_approval' => ! empty($s['awaiting_approval']) && $a['approvals'] === [],
                'approvals' => $a['approvals'],
                'channels' => $a['channels'],
            ];
        }

        return $out;
    }

    /**
     * The students behind one run: every drafted student, and for each reminder that went out its channel, masked contact,
     * amount, wording, time, the provider's response and delivery status, and every attempt.
     *
     * @return array<string,mixed>|null null when this institute has no such run
     */
    public function runDetail(McpRequestContext $ctx, string $runId): ?array
    {
        $inst = $ctx->selectedInstituteId;
        $cycleRow = $this->cycleId($inst, $runId);
        if ($cycleRow === null) {
            return null;
        }

        $cycle = DB::table('ai_audit_logs')->where('id', $cycleRow)->where('sub_institute_id', $inst)->first();
        $summary = (array) ($this->payload($cycle)['summary'] ?? []);
        $a = $this->approvalAggregate($inst, $runId);

        // Every ledger row this run's deliveries wrote, then grouped into one line per student and channel.
        $lines = [];
        foreach ($a['references'] as $reference) {
            try {
                $h = $this->reminders->history($ctx, ['batch' => (string) $reference, 'limit' => 200]);
            } catch (Throwable) {
                continue;
            }
            foreach (($h['data']['reminders'] ?? []) as $r) {
                $key = ((int) $r['student_id']) . ':' . $r['channel'];
                $lines[$key]['attempts'][] = [
                    'at' => $r['recorded_at'],
                    'status' => $r['status'] === 'sent' ? 'accepted' : $r['status'],
                    'detail' => $r['detail'],
                    'provider_id' => $r['provider_id'],
                ];
                $lines[$key]['rows'][] = $r;
            }
        }

        $students = [];
        foreach ($lines as $line) {
            $rows = $line['rows'];
            usort($rows, static fn ($x, $y) => $x['reminder_id'] <=> $y['reminder_id']);
            $accepted = array_values(array_filter($rows, static fn ($r) => $r['status'] === 'sent'));
            $final = $accepted !== [] ? $accepted[0] : end($rows);
            $attempts = $line['attempts'];
            usort($attempts, static fn ($x, $y) => strcmp((string) $x['at'], (string) $y['at']));
            $students[] = [
                'student_id' => $final['student_id'],
                'student_name' => $final['student_name'],
                'class' => $final['class'],
                'channel' => $final['channel'],
                'contact' => $final['sent_to'],
                'outstanding' => $final['outstanding'],
                'deadline' => $final['deadline'],
                'message' => $final['message'],
                'status' => $final['status'] === 'sent' ? 'accepted' : $final['status'],
                'sent_at' => $accepted !== [] ? $accepted[0]['recorded_at'] : null,
                'provider_response' => $final['detail'],
                'provider_id' => $final['provider_id'],
                'delivery_status' => $final['delivery_status'],
                'delivery_note' => $final['delivery_note'],
                'sent_status' => $final['status_trail']['sent'] ?? null,
                'delivery' => $final['status_trail']['delivery'] ?? null,
                'read' => $final['status_trail']['read'] ?? null,
                'agent' => ['id' => 'agt_fees_reminder_delivery', 'name' => 'Reminder Delivery Agent', 'step' => 4],
                'attempt_count' => count($attempts),
                'attempts' => $attempts,
                'batch' => $final['batch'],
            ];
        }
        usort($students, static fn ($x, $y) => [$x['student_name'], $x['channel']] <=> [$y['student_name'], $y['channel']]);

        return [
            'run_id' => $runId,
            'at' => (string) $cycle->created_at,
            'summary' => $summary,
            'approvals' => $a['approvals'],
            'drafted_students' => (array) ($summary['drafted_students'] ?? []),
            'students' => $students,
        ];
    }

    /**
     * What happened to the batch(es) approved for one run, from the stored approval and delivery events.
     *
     * @return array{approved:int,accepted:int,failed:int,pending:int,skipped:int,rejected:int,references:array<int,string>,approvals:array<int,array<string,mixed>>,channels:array<string,array<string,int>>}
     */
    private function approvalAggregate(int $inst, string $runId): array
    {
        $empty = ['approved' => 0, 'accepted' => 0, 'failed' => 0, 'pending' => 0, 'skipped' => 0, 'rejected' => 0, 'references' => [], 'approvals' => [], 'channels' => []];
        $rid = preg_replace('/[^a-f0-9-]/', '', $runId);
        if ($rid === '' || ! Schema::hasTable('ai_audit_logs')) {
            return $empty;
        }

        $out = $empty;
        $ids = [];
        foreach (DB::table('ai_audit_logs')->where('event_type', self::APPROVAL_EVENT)->where('sub_institute_id', $inst)
            ->where('payload', 'like', '%"run_id":"' . $rid . '"%')->orderBy('id')->get() as $row) {
            $p = $this->payload($row);
            $ids[] = (int) $row->id;
            $count = 0;
            foreach ((array) ($p['channels'] ?? []) as $ch => $c) {
                $count += (int) ($c['recipient_count'] ?? 0);
                $out['channels'][$ch]['approved'] = ($out['channels'][$ch]['approved'] ?? 0) + (int) ($c['recipient_count'] ?? 0);
            }
            $out['approved'] += $count;
            $out['approvals'][] = ['id' => (int) $row->id, 'at' => (string) $row->created_at, 'approved_by' => $p['approved_by'] ?? null, 'reminders' => $count, 'expires_at' => $p['expires_at'] ?? null];
        }
        if ($ids === []) {
            return $out;
        }

        // Final state per student and channel: accepted if any attempt was accepted, otherwise the latest outcome.
        $final = [];
        $rejected = [];
        $pattern = '"approval_id":(' . implode('|', $ids) . ')[,}]';
        foreach (DB::table('ai_audit_logs')->where('event_type', self::DELIVERY_EVENT)->where('sub_institute_id', $inst)
            ->whereRaw('payload REGEXP ?', [$pattern])->orderBy('id')->get() as $row) {
            $p = $this->payload($row);
            foreach ((array) ($p['channels'] ?? []) as $key => $c) {
                $ch = (string) ($c['channel'] ?? str_replace('retry:', '', (string) $key));
                foreach ((array) ($c['references'] ?? []) as $ref) {
                    $out['references'][] = (string) $ref;
                }
                if (in_array($c['status'] ?? '', ['refused', 'changed', 'disabled'], true)) {
                    $rejected[$ch] = true;
                }
                foreach ((array) ($c['recipients'] ?? []) as $r) {
                    $k = $ch . ':' . (int) $r['student_id'];
                    if (($final[$k]['status'] ?? null) === 'accepted') {
                        continue;
                    }
                    $final[$k] = ['channel' => $ch, 'status' => $r['status'], 'retryable' => ! empty($r['retryable'])];
                }
            }
        }

        $out['references'] = array_values(array_unique($out['references']));
        $out['rejected'] = count($rejected);
        foreach ($final as $f) {
            $ch = $f['channel'];
            $bucket = match (true) {
                $f['status'] === 'accepted' => 'accepted',
                $f['status'] === 'failed' && $f['retryable'] => 'pending',
                $f['status'] === 'failed' => 'failed',
                default => 'skipped',
            };
            $out[$bucket]++;
            $out['channels'][$ch][$bucket] = ($out['channels'][$ch][$bucket] ?? 0) + 1;
        }

        return $out;
    }

    // ───────────────────────────── message activity ─────────────────────────────

    /**
     * Every message, newest first, with sent / delivered / read as three separate statuses, who it went to (masked), the
     * wording, the channel, the time, the provider's own response and which actor sent it:
     *
     *   agent   sent by the Reminder Delivery Agent (Agent 4) in an automation run
     *   manual  sent by a person or the assistant through the reminder tool (no agent)
     *   test    a one-off provider test from the console (no agent)
     *
     * Nothing here is delivered or read unless the provider said so; email says "not supported".
     *
     * @return array<int,array<string,mixed>>
     */
    public function messageActivity(McpRequestContext $ctx, int $limit = 40, ?string $channel = null): array
    {
        $inst = $ctx->selectedInstituteId;
        $limit = min(max($limit, 1), 100);
        // One channel only when asked: the other channels' records are never fetched, so a busy channel cannot push
        // another channel's messages out of the window.
        $channel = in_array($channel, FeesReminderService::CHANNELS, true) ? $channel : null;

        // Which send references belong to an automation run: those are Agent 4's.
        $byReference = [];
        if (Schema::hasTable('ai_audit_logs')) {
            $approvalRun = [];
            foreach (DB::table('ai_audit_logs')->where('event_type', self::APPROVAL_EVENT)->where('sub_institute_id', $inst)->orderByDesc('id')->limit(200)->get(['id', 'payload']) as $row) {
                $approvalRun[(int) $row->id] = $this->payload($row)['run_id'] ?? null;
            }
            foreach (DB::table('ai_audit_logs')->where('event_type', self::DELIVERY_EVENT)->where('sub_institute_id', $inst)->orderByDesc('id')->limit(200)->get(['payload']) as $row) {
                $p = $this->payload($row);
                foreach ((array) ($p['channels'] ?? []) as $c) {
                    foreach ((array) ($c['references'] ?? []) as $ref) {
                        $byReference[(string) $ref] = $approvalRun[(int) ($p['approval_id'] ?? 0)] ?? ($p['run_id'] ?? null);
                    }
                }
            }
        }

        $items = [];
        $agent = ['id' => 'agt_fees_reminder_delivery', 'name' => 'Reminder Delivery Agent', 'step' => 4];

        $history = $this->reminders->history($ctx, ['limit' => $limit] + ($channel !== null ? ['channel' => $channel] : []));
        foreach (($history['data']['reminders'] ?? []) as $r) {
            $fromAgent = isset($byReference[(string) $r['batch']]);
            $items[] = [
                'at' => $r['recorded_at'],
                'source' => $fromAgent ? 'agent' : 'manual',
                'agent' => $fromAgent ? $agent : null,
                'run_id' => $fromAgent ? $byReference[(string) $r['batch']] : null,
                'channel' => $r['channel'],
                'recipient' => $r['sent_to'],
                'student_id' => $r['student_id'],
                'student_name' => $r['student_name'],
                'class' => $r['class'],
                'outstanding' => $r['outstanding'],
                'message' => $r['message'],
                'sent_status' => $r['status_trail']['sent'] ?? null,
                'delivery' => $r['status_trail']['delivery'] ?? null,
                'read' => $r['status_trail']['read'] ?? null,
                'provider_response' => $r['detail'],
                'provider_id' => $r['provider_id'],
                'batch' => $r['batch'],
            ];
        }

        foreach (DB::table('ai_audit_logs')->where('event_type', 'module.fees.test_message')->where('sub_institute_id', $inst)->orderByDesc('id')->limit(200)->get(['payload', 'created_at']) as $row) {
            $p = $this->payload($row);
            $rowChannel = (string) ($p['channel'] ?? '');
            if ($channel !== null && $rowChannel !== $channel) {
                continue;
            }
            $channelOfRow = $rowChannel;
            $status = ($p['status'] ?? '') === 'sent' ? 'sent' : 'failed';
            // Only the WhatsApp text survives in the Communication log; for the others the console did not keep the wording.
            $text = $p['message'] ?? null;
            if ($text === null && $channelOfRow === 'whatsapp' && ! empty($p['provider_id'])) {
                try {
                    $text = DB::table('whatsapp_sent_messages')->where('uri', $p['provider_id'])->orderByDesc('id')->value('message');
                } catch (Throwable) {
                    $text = null;
                }
            }
            $trail = $this->reminders->messageStatus($channelOfRow, $status, $p['provider_id'] ?? null, (string) $row->created_at, $ctx);
            $items[] = [
                'at' => (string) $row->created_at,
                'source' => 'test',
                'agent' => null,
                'run_id' => null,
                'channel' => $channelOfRow,
                'recipient' => $p['to'] ?? null,
                'student_id' => null,
                'student_name' => 'Test recipient',
                'class' => null,
                'outstanding' => null,
                'message' => $text,
                'sent_status' => $trail['sent'],
                'delivery' => $trail['delivery'],
                'read' => $trail['read'],
                'provider_response' => $p['detail'] ?? null,
                'provider_id' => $p['provider_id'] ?? null,
                'batch' => null,
            ];
        }

        usort($items, static fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($items, 0, $limit);
    }

    // ───────────────────────────── internals ─────────────────────────────

    private function latest(string $event, int $inst): ?object
    {
        if (! Schema::hasTable('ai_audit_logs')) {
            return null;
        }

        return DB::table('ai_audit_logs')->where('event_type', $event)->where('sub_institute_id', $inst)->orderByDesc('id')->first() ?: null;
    }

    /** @return array<string,mixed> */
    private function payload(object $row): array
    {
        try {
            $p = json_decode((string) $row->payload, true);

            return is_array($p) ? $p : [];
        } catch (Throwable) {
            return [];
        }
    }
}
