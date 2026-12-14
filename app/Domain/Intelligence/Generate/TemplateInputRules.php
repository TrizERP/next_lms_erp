<?php

namespace App\Domain\Intelligence\Generate;

use App\Domain\Intelligence\Gateway\GatewayException;

/**
 * Validates `input` for POST /v1/generate in template mode exactly as GenerateTemplateInput in
 * docs/intelligence-api/openapi.yaml describes it. Every problem is reported together under `input.*`.
 *
 * Callers name a template, never a prompt: that is what keeps generation governable, so there is deliberately no
 * free-text prompt field here and unknown fields (including `capability`, which only completion mode has) are refused.
 */
final class TemplateInputRules
{
    // The D modifier makes `$` mean end of string only; without it a trailing newline would pass.
    private const KEY_PATTERN = '/^[A-Za-z0-9._-]{1,120}$/D';
    private const VARIABLE_KEY_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/D';
    private const ENTITY_PATTERN = '/^[a-z_]{2,50}$/D';
    private const ID_PATTERN = '/^[0-9]{1,18}$/D';

    private const MAX_PURPOSE = 120;
    private const MAX_VARIABLES = 50;
    // Template variables are page data, not documents: this matches the 80,000-character cap on a completion message.
    private const MAX_VARIABLES_BYTES = 100000;

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws GatewayException validation_failed
     */
    public function parse(array $input): TemplateRequest
    {
        $errors = [];

        $unknown = array_diff(array_keys($input), ['mode', 'template_key', 'purpose', 'variables', 'subject', 'case_id']);
        if ($unknown !== []) {
            $errors['input'][] = 'input has unsupported fields for template mode: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        $key = $input['template_key'] ?? null;
        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            $errors['input.template_key'][] = 'input.template_key is required (1 to 120 letters, digits, dot, dash or underscore).';
            $key = '';
        }

        $purpose = $input['purpose'] ?? null;
        if (! is_string($purpose) || trim($purpose) === '' || mb_strlen($purpose) > self::MAX_PURPOSE) {
            $errors['input.purpose'][] = 'input.purpose is required (1 to ' . self::MAX_PURPOSE . ' characters).';
            $purpose = '';
        }

        $variables = $this->variables($input['variables'] ?? [], $errors);
        [$entity, $subjectId] = $this->subject($input['subject'] ?? null, $errors);

        $caseId = $input['case_id'] ?? null;
        if ($caseId !== null && (! is_int($caseId) || $caseId < 1)) {
            $errors['input.case_id'][] = 'input.case_id must be a positive whole number.';
            $caseId = null;
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return new TemplateRequest($key, $purpose, $variables, $entity, $subjectId, $caseId);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function variables(mixed $value, array &$errors): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['input.variables'][] = 'input.variables must be an object.';

            return [];
        }

        if (count($value) > self::MAX_VARIABLES) {
            $errors['input.variables'][] = 'input.variables may hold at most ' . self::MAX_VARIABLES . ' variables.';

            return [];
        }

        $bad = [];
        foreach (array_keys($value) as $name) {
            if (! is_string($name) || preg_match(self::VARIABLE_KEY_PATTERN, $name) !== 1) {
                $bad[] = (string) $name;
            }
        }
        if ($bad !== []) {
            $errors['input.variables'][] = 'Variable names may use letters, digits, dot, dash and underscore only (1 to 64 characters).';

            return [];
        }

        $encoded = json_encode($value);
        if ($encoded === false || strlen($encoded) > self::MAX_VARIABLES_BYTES) {
            $errors['input.variables'][] = 'input.variables is too large.';

            return [];
        }

        return $value;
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

        // JSON clients send ids as numbers or strings; both are taken, but only digits survive.
        $id = $value['id'] ?? null;
        $idText = is_int($id) ? (string) $id : $id;
        if (! is_string($idText) || preg_match(self::ID_PATTERN, $idText) !== 1 || (int) $idText < 1) {
            $errors['input.subject.id'][] = 'input.subject.id is required and must be a positive whole number.';
        }

        if (count($errors) > $before) {
            return [null, null];
        }

        return [$entity, (int) $idText];
    }
}
