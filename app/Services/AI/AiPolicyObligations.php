<?php

namespace App\Services\AI;

/**
 * What a resolved AI policy obliges the SERVER to do, so the rule does not depend on the screen remembering it.
 *
 * The policy row stores five flags that nothing read until now. Their exact behaviour:
 *
 *  - `require_disclosure`      The response always carries a `disclosure` statement, and generated TEXT has it appended to the content itself, so
 *                              it travels with the words rather than beside them. It cannot be switched off by the caller.
 *  - `require_acknowledgement` The request is REFUSED (HTTP 428, code `acknowledgement_required`, with the disclosure text) unless it carries
 *                              `acknowledged: true`, i.e. the person has been shown the disclosure and accepted it. Nothing is generated or
 *                              answered before that.
 *  - `ai_detection_required`   and
 *    `plagiarism_check_required`  Declare that a detector must examine the content. This platform has NO detector integration: `detection_provider` and
 *                              `detection_threshold` are stored but nothing can run them. So the status is always `not_run`, `passed` is null,
 *                              and the reason says why. It is never reported as completed or passed, and no score is invented. If a detector is
 *                              integrated later, it must replace `detection()` and report a real result.
 *
 * Every obligation is read from the policy resolved for THIS school (AiPolicyResolver is tenant-scoped); a school with no policy, or whose
 * policy sets none of these flags, gets `active: false` and no change in behaviour.
 */
final class AiPolicyObligations
{
    public const DISCLOSURE_TEXT = 'This content was produced with the help of AI. Check it before you rely on it.';

    /**
     * @param  array<string, mixed>  $resolution  the result of AiPolicyResolver::resolve()
     * @return array<string, mixed>
     */
    public static function from(array $resolution): array
    {
        $policy = is_array($resolution['policy'] ?? null) ? $resolution['policy'] : null;

        if ($policy === null) {
            return ['active' => false, 'policy_id' => null, 'disclosure' => ['required' => false], 'acknowledgement' => ['required' => false], 'detection' => []];
        }

        $disclosure = (bool) ($policy['require_disclosure'] ?? false);
        $acknowledgement = (bool) ($policy['require_acknowledgement'] ?? false);
        $detection = [
            'ai_detection' => self::detection((bool) ($policy['ai_detection_required'] ?? false), $policy),
            'plagiarism' => self::detection((bool) ($policy['plagiarism_check_required'] ?? false), $policy),
        ];

        return [
            'active' => $disclosure || $acknowledgement || $detection['ai_detection']['required'] || $detection['plagiarism']['required'],
            'policy_id' => $resolution['policy_id'] ?? null,
            // The acknowledgement is of the disclosure, so a policy that asks for it also shows it.
            'disclosure' => ['required' => $disclosure || $acknowledgement, 'text' => $disclosure || $acknowledgement ? self::DISCLOSURE_TEXT : null],
            'acknowledgement' => ['required' => $acknowledgement],
            'detection' => $detection,
        ];
    }

    /** True when the request has to be refused because the person has not acknowledged the disclosure. */
    public static function acknowledgementMissing(array $obligations, bool $acknowledged): bool
    {
        return ($obligations['acknowledgement']['required'] ?? false) === true && ! $acknowledged;
    }

    /** The body for the 428 answer. @return array<string, mixed> */
    public static function acknowledgementRequired(array $obligations): array
    {
        return [
            'code' => 'acknowledgement_required',
            'disclosure' => $obligations['disclosure']['text'] ?? self::DISCLOSURE_TEXT,
            'policy_id' => $obligations['policy_id'] ?? null,
        ];
    }

    /** Text with the disclosure appended, when the policy requires one. */
    public static function disclose(string $text, array $obligations): string
    {
        if (($obligations['disclosure']['required'] ?? false) !== true) {
            return $text;
        }

        $statement = (string) ($obligations['disclosure']['text'] ?? self::DISCLOSURE_TEXT);

        return str_contains($text, $statement) ? $text : rtrim($text) . "\n\n" . $statement;
    }

    /**
     * The honest state of a required check. No detector exists, so a required check has NOT run.
     *
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    private static function detection(bool $required, array $policy): array
    {
        if (! $required) {
            return ['required' => false, 'status' => 'not_required', 'passed' => null];
        }

        $provider = trim((string) ($policy['detection_provider'] ?? ''));

        return [
            'required' => true,
            'status' => 'not_run',
            'passed' => null,
            'provider' => $provider !== '' ? $provider : null,
            'threshold' => $policy['detection_threshold'] ?? null,
            'reason' => $provider !== ''
                ? "The policy names \"{$provider}\", but no detector is integrated on this platform, so nothing was checked."
                : 'The policy requires a check but names no detection provider, and no detector is integrated on this platform, so nothing was checked.',
        ];
    }
}
