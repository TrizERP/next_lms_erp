<?php

namespace App\Domain\AI\Orchestration;

/**
 * Turns the real error text / state signals of a failed or stuck task into a named cause, a plain-language reason and
 * the recovery that is actually safe. It never invents a cause: when nothing matches it says "unknown" and shows the
 * original message untouched, so the dashboard never hides a failure behind a guess.
 *
 * `auto` is what the orchestrator may do on its own (retry / resume use the existing bounded budgets), `ask_admin` and
 * `approve` always need a person, `none` needs someone to fix the underlying thing first.
 */
final class FailureDiagnosis
{
    /** ordered: first match wins. [cause, label, pattern, auto, action] */
    private const RULES = [
        ['missing_input', 'Required input is missing', '/(no academic year could be resolved|missing (required )?(input|field|parameter)|is required|not provided|no .* (was|were) (selected|provided))/i', 'ask_admin',
            'Provide the missing value in the question box; only this task waits and it resumes from its last checkpoint.'],
        ['no_data', 'There is no data for this agent to work on', '/(no students are enrolled|no (fee )?(records?|data|receipts?|enrol\w*) (exist|found|available|for this)|nothing to (process|analy[sz]e)|no fee position)/i', 'ask_admin',
            'Choose a different academic year (or confirm this institute has data for the one used); only this task waits and it resumes from its checkpoint.'],
        ['credential_missing', 'A credential or API key is missing or rejected', '/(api key|apikey|unauthori[sz]ed|invalid (token|credentials?)|authentication failed|\b401\b|\b403\b|key (was )?(revoked|expired|invalid))/i', 'none',
            'Fix or replace the credential in Settings, then resume the run.'],
        ['model_quota', 'The AI model or provider refused (quota or rate limit)', '/(quota|rate.?limit|too many requests|\b429\b|resource.?exhausted|billing)/i', 'retry',
            'Wait for the provider limit to reset or switch the model, then resume; the run retries within its bounded budget.'],
        ['model_unavailable', 'The AI model or provider is unavailable', '/(\b50[0-4]\b|overloaded|service unavailable|model .* (not found|unavailable)|provider .* (down|unreachable)|could not (reach|connect)|connection (refused|reset)|timed out connecting|curl error)/i', 'retry',
            'Retry later or switch the model; the run resumes from its last checkpoint.'],
        ['config_missing', 'A required setting or configuration is missing', '/(not configured|configuration (is )?missing|no (provider|channel|gateway) (is )?(enabled|configured)|missing config|\.env|setting .* (missing|not set))/i', 'none',
            'Complete the setting for this institute, then resume.'],
        ['approval_pending', 'Waiting for an administrator\'s approval', '/(awaiting approval|needs? (an )?(administrator|admin)? ?approval|not approved|approve to deliver)/i', 'approve',
            'Review what will be sent and approve it. Nothing is sent before then.'],
        ['gate_failed', 'A quality gate stopped the pipeline', '/(gate [0-9]+ failed|could not be grounded|did not meet its safety checks)/i', 'none',
            'The stage\'s own checks failed, so re-running would give the same result. Read the failed check below and fix the data or setting it names.'],
        ['handoff_failed', 'The hand-off between two agents failed', '/(handoff|hand-off|expects agent [0-9]+ next|cannot run yet)/i', 'resume',
            'Resume from the last checkpoint; the failed stage re-runs and finished stages are kept.'],
        ['dependency_failed', 'An upstream task this one depends on did not finish', '/(dependency|blocked by|upstream|depends on)/i', 'resume',
            'Fix the upstream task first; this one continues after it.'],
        ['timeout', 'The task ran out of time', '/(timed? ?out|time limit|deadline)/i', 'resume',
            'Resume from the last checkpoint; completed stages are not repeated.'],
        ['lease_expired', 'The worker that was running this stopped responding', '/(lease (has )?expired|worker (died|stopped|crashed)|heartbeat)/i', 'resume',
            'Resume from the last checkpoint on a live worker.'],
        ['run_expired', 'The saved run state expired before the run finished', '/(not found or has expired|has expired|run was not found)/i', 'resume',
            'Resume: the saved checkpoint is restored and only unfinished stages run.'],
        ['data_unavailable', 'The data this agent reads is not available', '/(no such table|table .* (doesn\'t|does not) exist|unknown column|sqlstate|database|db gone)/i', 'none',
            'Check the database connection or that this module\'s tables exist for the institute.'],
    ];

    /**
     * @param  array<string, mixed>  $hints  optional: status, stuck_for_minutes, worker_alive(bool)
     * @return array{cause: string, label: string, reason: string, auto: string, action: string, recoverable: bool}
     */
    public static function classify(?string $message, array $hints = []): array
    {
        $message = trim((string) $message);

        if (($hints['worker_alive'] ?? true) === false) {
            return self::row('worker_stopped', 'The background worker is not running', $message ?: 'No worker is processing queued work.', 'none',
                'Start the queue worker (needs your approval); queued work continues from its checkpoint.');
        }
        if (($hints['stuck_for_minutes'] ?? 0) >= 30 && $message === '') {
            return self::row('no_progress', 'The task is not making progress', sprintf('Running for %d minutes with no new checkpoint.', (int) $hints['stuck_for_minutes']), 'resume',
                'Resume from the last checkpoint.');
        }

        foreach (self::RULES as [$cause, $label, $pattern, $auto, $action]) {
            if ($message !== '' && preg_match($pattern, $message) === 1) {
                return self::row($cause, $label, $message, $auto, $action);
            }
        }

        return self::row('unknown', 'The agent reported an error', $message !== '' ? $message : 'No reason was recorded.', 'none',
            'Open the stage details to read the original error.');
    }

    private static function row(string $cause, string $label, string $reason, string $auto, string $action): array
    {
        return [
            'cause' => $cause,
            'label' => $label,
            'reason' => mb_substr($reason, 0, 500),
            'auto' => $auto,
            'action' => $action,
            'recoverable' => in_array($auto, ['retry', 'resume', 'ask_admin', 'approve'], true),
        ];
    }
}
