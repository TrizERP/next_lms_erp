<?php

namespace App\Domain\Intelligence\Jobs;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Domain\Intelligence\Gateway\GatewayException;

/**
 * Validates `input` for POST /v1/workflows exactly as WorkflowInput in docs/intelligence-api/openapi.yaml describes
 * it, and the Idempotency-Key header. Problems are reported under `input.*`.
 */
final class WorkflowStartRules
{
    // The D modifier makes `$` mean end of string only; without it a trailing newline would pass.
    private const KEY_PATTERN = '/^[a-z0-9_-]{2,100}$/D';
    private const ENTITY_PATTERN = '/^[a-z_]{2,50}$/D';
    private const IDEMPOTENCY_PATTERN = '/^[A-Za-z0-9._:\-]{8,128}$/D';

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws GatewayException validation_failed
     */
    public function parse(array $input): WorkflowStart
    {
        $errors = [];

        $unknown = array_diff(array_keys($input), ['workflow_key', 'goal', 'subject', 'input', 'max_agents']);
        if ($unknown !== []) {
            $errors['input'][] = 'input has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        $key = $input['workflow_key'] ?? null;
        $goal = $input['goal'] ?? null;

        if (($key === null) === ($goal === null)) {
            $errors['input'][] = 'Give exactly one of input.workflow_key (a named workflow) or input.goal (a request for the orchestrator).';
        }

        if ($key !== null && (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1)) {
            $errors['input.workflow_key'][] = 'input.workflow_key must be 2 to 100 lower-case letters, digits, dash or underscore.';
            $key = null;
        } elseif ($key === CentralAgentRegistry::MASTER_AGENT_KEY) {
            // The orchestrator's own definition backs the queue; it is reached through `goal`, never started by name.
            $errors['input.workflow_key'][] = 'This key cannot be started by name. Use input.goal.';
            $key = null;
        }

        if ($goal !== null && (! is_string($goal) || trim($goal) === '' || mb_strlen($goal) > 2000)) {
            $errors['input.goal'][] = 'input.goal must be a non-empty string of at most 2000 characters.';
            $goal = null;
        }

        [$entity, $id] = $this->subject($input['subject'] ?? null, $errors);

        $payload = $input['input'] ?? [];
        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            $errors['input.input'][] = 'input.input must be an object.';
            $payload = [];
        }

        $maxAgents = $input['max_agents'] ?? null;
        if ($maxAgents !== null && (! is_int($maxAgents) || $maxAgents < 1 || $maxAgents > 12)) {
            $errors['input.max_agents'][] = 'input.max_agents must be a whole number from 1 to 12.';
            $maxAgents = null;
        }
        if ($maxAgents !== null && $key !== null) {
            $errors['input.max_agents'][] = 'input.max_agents only applies to input.goal.';
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return new WorkflowStart($key, $goal === null ? null : trim($goal), $entity, $id, $payload, $maxAgents);
    }

    /**
     * An absent key is fine (the call is then not retry-safe). A present one must be usable as a key: a blank or huge
     * value would be a silent no-op, so it is refused.
     *
     * @throws GatewayException validation_failed
     */
    public function idempotencyKey(?string $header): ?string
    {
        if ($header === null) {
            return null;
        }

        if (preg_match(self::IDEMPOTENCY_PATTERN, $header) !== 1) {
            throw GatewayException::validationFailed(['Idempotency-Key' => ['Idempotency-Key must be 8 to 128 characters: letters, digits, dot, dash, underscore or colon.']]);
        }

        return $header;
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{0: ?string, 1: ?int}
     */
    private function subject(mixed $value, array &$errors): array
    {
        if ($value === null) {
            return [null, null];
        }

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['input.subject'][] = 'input.subject must be an object with entity and id.';

            return [null, null];
        }

        $before = count($errors);

        $unknown = array_diff(array_keys($value), ['entity', 'id']);
        if ($unknown !== []) {
            $errors['input.subject'][] = 'input.subject has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        $entity = $value['entity'] ?? null;
        if (! is_string($entity) || preg_match(self::ENTITY_PATTERN, $entity) !== 1) {
            $errors['input.subject.entity'][] = 'input.subject.entity is required (lower-case letters and underscores).';
        }

        $id = $value['id'] ?? null;
        $idText = is_int($id) ? (string) $id : $id;
        if (! is_string($idText) || preg_match('/^[0-9]{1,18}$/D', $idText) !== 1 || (int) $idText < 1) {
            $errors['input.subject.id'][] = 'input.subject.id is required and must be a positive whole number.';
        }

        if (count($errors) > $before) {
            return [null, null];
        }

        return [$entity, (int) $idText];
    }
}
