<?php

namespace App\Domain\Intelligence\Recommend;

use App\Domain\Intelligence\Gateway\GatewayException;
use Illuminate\Support\Facades\Validator;

/**
 * Validates `input` for POST /v1/recommend exactly as RecommendInput in docs/intelligence-api/openapi.yaml
 * describes it, plus the module adapter's own subject and filter rules. Every problem is reported under `input.*`.
 */
final class RecommendInputRules
{
    // The D modifier makes `$` mean end of string only; without it a trailing newline would pass.
    private const ENTITY_PATTERN = '/^[a-z_]{2,50}$/D';
    private const ID_PATTERN = '/^[0-9]{1,18}$/D';

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws GatewayException validation_failed
     */
    public function parse(array $input, RecommendAdapter $adapter): RecommendRequest
    {
        $errors = [];

        $unknown = array_diff(array_keys($input), ['subject', 'syear', 'limit', 'filters']);
        if ($unknown !== []) {
            $errors['input'][] = 'input has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        [$entity, $id] = $this->subject($input['subject'] ?? null, $adapter, $errors);

        $syear = $input['syear'] ?? null;
        if ($syear !== null && (! is_string($syear) || $syear === '' || mb_strlen($syear) > 20)) {
            $errors['input.syear'][] = 'input.syear must be a string of at most 20 characters.';
            $syear = null;
        }

        $limit = $input['limit'] ?? 10;
        if (! is_int($limit) || $limit < 1 || $limit > 50) {
            $errors['input.limit'][] = 'input.limit must be a whole number from 1 to 50.';
            $limit = 10;
        }

        $filters = $this->filters($input['filters'] ?? [], $adapter, $entity !== null, $errors);

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return new RecommendRequest($entity, $id, $syear, $limit, $filters);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{0: ?string, 1: ?int}
     */
    private function subject(mixed $value, RecommendAdapter $adapter, array &$errors): array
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
            $entity = null;
        } elseif ($adapter->subjectEntities() !== null && ! in_array($entity, $adapter->subjectEntities(), true)) {
            $errors['input.subject.entity'][] = 'For module ' . $adapter->module() . ' input.subject.entity must be one of: '
                . implode(', ', $adapter->subjectEntities()) . '.';
            $entity = null;
        }

        // JSON clients send ids as numbers or strings; both are taken, but only digits survive.
        $id = $value['id'] ?? null;
        $idText = is_int($id) ? (string) $id : $id;
        if (! is_string($idText) || preg_match(self::ID_PATTERN, $idText) !== 1 || (int) $idText < 1) {
            $errors['input.subject.id'][] = 'input.subject.id is required and must be a positive whole number.';
            $idText = null;
        }

        if (count($errors) > $before || $entity === null || $idText === null) {
            return [null, null];
        }

        return [$entity, (int) $idText];
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, mixed>
     */
    private function filters(mixed $value, RecommendAdapter $adapter, bool $hasSubject, array &$errors): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['input.filters'][] = 'input.filters must be an object.';

            return [];
        }

        if ($value === []) {
            return [];
        }

        $rules = $adapter->filterRules();
        $unknown = array_diff(array_keys($value), array_keys($rules));
        if ($unknown !== []) {
            $allowed = $rules === [] ? 'none' : implode(', ', array_keys($rules));
            $errors['input.filters'][] = 'Module ' . $adapter->module() . ' does not support these filters: '
                . implode(', ', array_map('strval', $unknown)) . '. Supported: ' . $allowed . '.';

            return [];
        }

        // The module's filters narrow a per-subject answer; without a subject they would silently do nothing.
        if (! $hasSubject) {
            $errors['input.filters'][] = 'input.filters needs input.subject.';

            return [];
        }

        $validator = Validator::make($value, array_map(static fn (string $rule): string => 'required|' . $rule, $rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $errors['input.filters.' . $field] = $messages;
            }

            return [];
        }

        return $validator->validated();
    }
}
