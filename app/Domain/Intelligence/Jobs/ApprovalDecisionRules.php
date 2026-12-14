<?php

namespace App\Domain\Intelligence\Jobs;

use App\Domain\Intelligence\Gateway\GatewayException;

/**
 * Validates the body of POST /v1/jobs/{job_id}/approval: `{approval_id, decision, comment?}` and nothing else.
 */
final class ApprovalDecisionRules
{
    /**
     * @param  array<string, mixed>  $body
     * @return array{approval_id: int, decision: string, comment: ?string}
     *
     * @throws GatewayException validation_failed
     */
    public function parse(array $body): array
    {
        $errors = [];

        $unknown = array_diff(array_keys($body), ['approval_id', 'decision', 'comment']);
        if ($unknown !== []) {
            $errors['body'][] = 'The body has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        $id = $body['approval_id'] ?? null;
        $idText = is_int($id) ? (string) $id : $id;
        if (! is_string($idText) || preg_match('/^[0-9]{1,18}$/D', $idText) !== 1 || (int) $idText < 1) {
            $errors['approval_id'][] = 'approval_id is required.';
        }

        $decision = $body['decision'] ?? null;
        if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
            $errors['decision'][] = 'decision must be "approve" or "reject".';
        }

        $comment = $body['comment'] ?? null;
        if ($comment !== null && (! is_string($comment) || mb_strlen($comment) > 1000)) {
            $errors['comment'][] = 'comment must be a string of at most 1000 characters.';
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return ['approval_id' => (int) $idText, 'decision' => $decision, 'comment' => $comment === null || trim($comment) === '' ? null : $comment];
    }
}
