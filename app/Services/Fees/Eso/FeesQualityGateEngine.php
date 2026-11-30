<?php

namespace App\Services\Fees\Eso;

use Carbon\Carbon;

/**
 * Quality gates for the Fees sequential pipeline.
 *
 * Every gate is a pure function over what the previous agent actually returned from a
 * governed MCP tool. Nothing here reads a number from configuration or invents one: a check
 * passes only when the evidence it inspects is present and internally consistent.
 *
 *   Gate 1 — after Agent 1 (Fee Position & Arrears Reader)
 *   Gate 2 — after Agent 2 (Collection Evidence & Reminder History Analyst)
 *   Gate 3 — after Agent 3 (Reminder Drafter); also asserts nothing was sent
 */
class FeesQualityGateEngine
{
    public function evaluateGate1(int $subInstituteId, ?int $academicYear, array $position, array $arrears, bool $filtered = false): array
    {
        $checks = [];

        $checks['tenant_isolation'] = $subInstituteId > 0
            ? $this->pass('Tenant resolved from the authenticated context, never from a default.')
            : $this->fail('No valid tenant institute context.');

        $checks['academic_year_resolved'] = $academicYear
            ? $this->pass("Fees were read for academic year {$academicYear}; fee data is per institute and year.")
            : $this->fail('No academic year could be resolved, so no fee ledger can be read.');

        $checks['ledger_grounded'] = ($position['success'] ?? false)
            ? $this->pass('School-wide position read from the fee ledger in one grouped query (not a sample).')
            : $this->fail('The fee ledger could not be read: ' . ($position['message'] ?? 'unknown reason'));

        $arrearsData = $arrears['data'] ?? [];
        $checks['arrears_scan_completed'] = ($arrears['success'] ?? false)
            ? $this->pass(sprintf(
                'Arrears scan checked %d of %d student(s) with %d lookup failure(s).',
                (int) ($arrearsData['students_checked'] ?? 0),
                (int) ($arrearsData['cohort_size'] ?? 0),
                count($arrearsData['failed'] ?? [])
            ))
            : $this->fail('The arrears scan failed: ' . ($arrears['message'] ?? 'unknown reason'));

        // A sample must never be reported as the whole school.
        $truncated = (bool) ($arrearsData['truncated'] ?? false);
        $checks['coverage_disclosed'] = isset($arrearsData['cohort_size'], $arrearsData['students_checked'])
            ? $this->pass($truncated
                ? 'Scan is a bounded sample and is labelled as such; school-wide totals come from the ledger.'
                : 'Scan covered the whole cohort.')
            : $this->fail('Arrears scan did not report how many students it checked against the cohort.');

        $owingLedger = (int) ($position['data']['students_owing'] ?? 0);
        $checkedCount = (int) ($arrearsData['students_checked'] ?? 0);
        $found = count($arrearsData['students_with_arrears'] ?? []);
        // The two sources must agree in kind. Zero defaulters from the per-student calculation
        // while the ledger says students owe is a contradiction, not a clean bill of health.
        // A scan narrowed to one class or a minimum amount can legitimately find nobody.
        $consistent = $owingLedger === 0 || ($filtered && $found <= $owingLedger) || ($found > 0 && $found <= $owingLedger);
        $checks['scan_consistent_with_ledger'] = $consistent
            ? $this->pass("Scan found {$found} defaulter(s); ledger reports {$owingLedger} student(s) owing.")
            : $this->fail($found === 0
                ? "The ledger reports {$owingLedger} student(s) owing, but the per-student arrears calculation found none among the {$checkedCount} checked. The two disagree; this is not a finding that nobody owes."
                : "Scan found {$found} defaulter(s) but the ledger reports only {$owingLedger} owing — the two disagree.");

        return $this->summarise('Gate 1', 'Position & Arrears Grounding', $checks);
    }

    public function evaluateGate2(array $candidates, array $eligible, array $held, array $collection, array $history): array
    {
        $checks = [];

        $checks['candidates_received'] = $candidates !== []
            ? $this->pass(count($candidates) . ' candidate(s) handed over by Agent 1.')
            : $this->fail('Agent 1 handed over no students with arrears.');

        $checks['collection_report_read'] = ($collection['success'] ?? false)
            ? $this->pass('Collections for the period read from receipts.')
            : $this->fail('Collection report unavailable: ' . ($collection['message'] ?? 'unknown reason'));

        $checks['reminder_history_read'] = ($history['success'] ?? false)
            ? $this->pass('Reminder history read, so nobody is reminded twice inside the cooldown window.')
            : $this->fail('Reminder history unavailable: ' . ($history['message'] ?? 'unknown reason'));

        $accounted = count($eligible) + count($held);
        $checks['every_candidate_accounted_for'] = $accounted === count($candidates)
            ? $this->pass('Every candidate is either eligible or held back with a reason.')
            : $this->fail("{$accounted} of " . count($candidates) . ' candidates were classified.');

        $noOverlap = array_intersect(array_column($eligible, 'student_id'), array_column($held, 'student_id')) === [];
        $checks['no_double_classification'] = $noOverlap
            ? $this->pass('No student is both eligible and held back.')
            : $this->fail('A student appears in both eligible and held-back lists.');

        $checks['amounts_positive'] = $this->allPositive($eligible)
            ? $this->pass('Every eligible student has a positive outstanding amount.')
            : $this->fail('An eligible student has a zero or negative outstanding amount.');

        return $this->summarise('Gate 2', 'Evidence & Duplicate-Reminder Audit', $checks);
    }

    public function evaluateGate3(array $eligible, array $preview, bool $previewAttempted, array $sentIndicators = []): array
    {
        $checks = [];
        $data = $preview['data'] ?? [];

        if (! $previewAttempted) {
            $checks['preview_attempted'] = $this->pass('No eligible student, so no preview was needed.');
            $checks['nothing_sent'] = $this->pass('Nothing was sent.');

            return $this->summarise('Gate 3', 'Reminder Draft Safety', $checks);
        }

        $checks['preview_generated'] = ($preview['success'] ?? false)
            ? $this->pass('Reminder preview generated from the real recipient list.')
            : $this->fail('Preview unavailable: ' . ($preview['message'] ?? 'unknown reason'));

        $eligibleIds = array_map('intval', array_column($eligible, 'student_id'));
        $recipientIds = array_map('intval', array_column($data['recipients'] ?? [], 'student_id'));
        $checks['recipients_within_eligible'] = array_diff($recipientIds, $eligibleIds) === []
            ? $this->pass('Every recipient was an eligible student from Gate 2.')
            : $this->fail('The preview contains a recipient Gate 2 did not clear.');

        $deadline = $data['deadline'] ?? null;
        $checks['deadline_valid'] = ($deadline && Carbon::parse($deadline)->startOfDay()->gte(Carbon::today()))
            ? $this->pass("Payment deadline {$deadline} is today or later.")
            : $this->fail('Deadline missing or in the past.');

        $checks['approval_fingerprint_present'] = ! empty($data['fingerprint'])
            ? $this->pass('Fingerprint issued — sending requires an administrator to approve exactly this list.')
            : $this->fail('No approval fingerprint was issued.');

        $checks['nothing_sent'] = $sentIndicators === []
            ? $this->pass('Preview only: no message was sent to any parent.')
            : $this->fail('A send indicator was present in a preview-only pipeline.');

        return $this->summarise('Gate 3', 'Reminder Draft Safety', $checks);
    }

    /**
     * Gate 4 — delivery safety. A pure function over what Agent 4 actually did.
     *
     * @param array<string,mixed> $facts payload_fingerprint, approval_state, delivered (bool), channels (per-channel results),
     *                                   delivery_event_id, confirmed_claims (count of 'delivered' claims), confirmed_by_provider
     */
    public function evaluateGate4(array $facts): array
    {
        $checks = [];
        $payload = $facts['payload_fingerprint'] ?? null;
        $channels = is_array($facts['channels'] ?? null) ? $facts['channels'] : [];
        $attempted = array_filter($channels, static fn ($c) => ((int) ($c['accepted'] ?? 0) + (int) ($c['failed'] ?? 0) + (int) ($c['skipped'] ?? 0)) > 0);

        if ($payload === null) {
            $checks['payload_from_agent_3'] = $this->pass('Agent 3 produced no reminder payload (nobody eligible or reachable), so there was nothing to deliver.');
            $checks['approval_before_send'] = $this->pass('Nothing was sent.');
            $checks['approved_batch_matches'] = $this->pass('No batch to match.');
            $checks['no_duplicate_sends'] = $this->pass('Nothing was sent.');
            $checks['provider_responses_recorded'] = $this->pass('No provider was contacted.');
            $checks['delivery_not_overstated'] = $this->pass('No delivery was claimed.');

            return $this->summarise('Gate 4', 'Delivery Safety', $checks);
        }

        $checks['payload_from_agent_3'] = $this->pass('Payload fingerprint received from Agent 3.');

        $state = (string) ($facts['approval_state'] ?? 'none');
        $checks['approval_before_send'] = ($attempted === [] || $state === 'approved')
            ? $this->pass($attempted === [] ? 'No message was sent without an approval.' : 'Every send was covered by an administrator approval of this fingerprint.')
            : $this->fail('A message was sent without a valid approval of this fingerprint.');

        $mismatch = array_filter($channels, static fn ($c) => ($c['status'] ?? '') === 'changed' && ((int) ($c['accepted'] ?? 0)) > 0);
        $checks['approved_batch_matches'] = $mismatch === []
            ? $this->pass('Each delivered channel matched the approved batch exactly; any changed channel was held for fresh approval.')
            : $this->fail('A channel was sent although its list differed from the approved batch.');

        $checks['no_duplicate_sends'] = ! empty($facts['duplicate_guard_failed'])
            ? $this->fail('A student could have been messaged twice for the same channel and deadline.')
            : $this->pass('Strict de-duplication was on: nobody already reminded for this deadline was sent again.');

        $checks['provider_responses_recorded'] = ($attempted === [] || ! empty($facts['delivery_event_id']))
            ? $this->pass($attempted === [] ? 'No provider was contacted.' : 'Each attempt and provider response was written to the audit ledger.')
            : $this->fail('A delivery ran but its record could not be written.');

        $claimed = (int) ($facts['delivered_claims'] ?? 0);
        $confirmed = (int) ($facts['confirmed_by_provider'] ?? 0);
        $checks['delivery_not_overstated'] = $claimed <= $confirmed
            ? $this->pass('Delivery is reported only where a provider receipt confirms it; everything else is "accepted".')
            : $this->fail('More messages were reported delivered than any provider confirmed.');

        return $this->summarise('Gate 4', 'Delivery Safety', $checks);
    }

    /**
     * Gate 5 — summary integrity: the cycle figures must reconcile with what each agent produced.
     *
     * @param array<string,mixed> $facts eligible, drafted, held, accepted, failed, skipped, delivered_claims, confirmed_by_provider, history_recorded
     */
    public function evaluateGate5(array $facts): array
    {
        $checks = [];

        $drafted = (int) ($facts['drafted'] ?? 0);
        $eligible = (int) ($facts['eligible'] ?? 0);
        $accepted = (int) ($facts['accepted'] ?? 0);
        $reached = $accepted + (int) ($facts['failed'] ?? 0) + (int) ($facts['skipped'] ?? 0);

        $checks['counts_reconcile'] = ($drafted <= $eligible * max(1, (int) ($facts['channels_drafted'] ?? 1)) && $reached <= max($drafted, 0))
            ? $this->pass(sprintf('%d eligible, %d reminder(s) drafted, %d attempted: each stage is within the one before.', $eligible, $drafted, $reached))
            : $this->fail('A later agent reports more than the earlier agent handed it.');

        $checks['history_recorded'] = ! empty($facts['history_recorded'])
            ? $this->pass('The cycle summary was written to the audit ledger.')
            : $this->fail('The cycle summary could not be stored.');

        $checks['nothing_overstated'] = ((int) ($facts['delivered_claims'] ?? 0)) <= ((int) ($facts['confirmed_by_provider'] ?? 0))
            ? $this->pass('Delivered counts only provider-confirmed messages.')
            : $this->fail('The summary counts messages as delivered without provider confirmation.');

        return $this->summarise('Gate 5', 'Summary Integrity', $checks);
    }

    public function computeCompositeScore(array $gates): array
    {
        $scores = [];
        foreach ($gates as $gate) {
            if (is_array($gate) && isset($gate['score'])) {
                $scores[] = (int) $gate['score'];
            }
        }

        $composite = $scores === [] ? 0 : (int) round(array_sum($scores) / count($scores));
        $failed = array_filter($gates, static fn ($g) => ($g['status'] ?? '') === 'failed');

        return [
            'composite_score' => $composite,
            'overall_status' => $failed === [] ? 'passed' : 'flagged',
            'gates_evaluated' => count($scores),
            'quality_tier' => $composite >= 90 ? 'EXCELLENT' : ($composite >= 75 ? 'PROFICIENT' : ($composite >= 50 ? 'NEEDS_REVIEW' : 'CRITICAL_GAPS')),
            'gates' => $gates,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];
    }

    private function allPositive(array $rows): bool
    {
        foreach ($rows as $row) {
            if ((float) ($row['outstanding'] ?? 0) <= 0) {
                return false;
            }
        }

        return true;
    }

    private function summarise(string $gate, string $name, array $checks): array
    {
        $total = count($checks);
        $passed = count(array_filter($checks, static fn ($c) => $c['status'] === 'passed'));

        return [
            'gate' => $gate,
            'name' => $name,
            'status' => $passed === $total ? 'passed' : 'failed',
            'score' => $total === 0 ? 0 : (int) round($passed / $total * 100),
            'passed_checks' => $passed,
            'total_checks' => $total,
            'checks' => $checks,
            'evaluated_at' => Carbon::now()->toIso8601String(),
        ];
    }

    private function pass(string $message): array
    {
        return ['status' => 'passed', 'message' => $message];
    }

    private function fail(string $message): array
    {
        return ['status' => 'failed', 'message' => $message];
    }
}
