<?php

namespace App\Domain\Intelligence\Read;

use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\KnowledgeGraph\TraversalSpec;

/**
 * Validates `input` for POST /v1/signals and POST /v1/graph/query exactly as SignalsInput and GraphQueryInput in
 * docs/intelligence-api/openapi.yaml describe them. Every problem is reported under `input.*`, and a value the
 * engines would quietly accept (an unknown severity widens a signal query to every severity) is refused here.
 */
final class ReadInputRules
{
    // The D modifier makes `$` mean end of string only; without it a trailing newline would pass.
    private const KEY_PATTERN = '/^[a-z0-9_.\-]{2,100}$/D';
    private const ENTITY_PATTERN = '/^[a-z_]{2,100}$/D';
    private const ID_PATTERN = '/^[A-Za-z0-9_\-]{1,64}$/D';
    private const RELATION_PATTERN = '/^[A-Za-z0-9_.\-]{1,80}$/D';

    /** The ladder SignalStore filters by; anything else would silently return every severity. */
    public const SEVERITIES = ['low', 'moderate', 'high', 'critical'];

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws GatewayException validation_failed
     */
    public function signals(array $input): SignalsQuery
    {
        $errors = [];

        $this->rejectUnknown($input, ['signal_key', 'min_severity', 'subject', 'limit'], 'input', $errors);

        $signalKey = $input['signal_key'] ?? null;
        if ($signalKey !== null && (! is_string($signalKey) || preg_match(self::KEY_PATTERN, $signalKey) !== 1)) {
            $errors['input.signal_key'][] = 'input.signal_key must be a signal key such as fees.collection_risk (lower-case letters, digits, dot, dash, underscore).';
            $signalKey = null;
        }

        $severity = $input['min_severity'] ?? null;
        if ($severity !== null && (! is_string($severity) || ! in_array($severity, self::SEVERITIES, true))) {
            $errors['input.min_severity'][] = 'input.min_severity must be one of: ' . implode(', ', self::SEVERITIES) . '.';
            $severity = null;
        }

        [$entity, $id] = $this->subject($input['subject'] ?? null, $errors);

        $limit = $input['limit'] ?? 50;
        if (! is_int($limit) || $limit < 1 || $limit > 200) {
            $errors['input.limit'][] = 'input.limit must be a whole number from 1 to 200.';
            $limit = 50;
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return new SignalsQuery($signalKey, $severity, $entity, $id, $limit);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws GatewayException validation_failed
     */
    public function graph(array $input): TraversalSpec
    {
        $errors = [];

        $this->rejectUnknown($input, ['entity', 'id', 'path', 'relations', 'max_depth', 'limit'], 'input', $errors);

        $entity = $input['entity'] ?? null;
        if (! is_string($entity) || preg_match(self::ENTITY_PATTERN, $entity) !== 1) {
            $errors['input.entity'][] = 'input.entity is required (lower-case letters and underscores).';
        }

        $id = $input['id'] ?? null;
        $idText = is_int($id) ? (string) $id : $id;
        if (! is_string($idText) || preg_match(self::ID_PATTERN, $idText) !== 1) {
            $errors['input.id'][] = 'input.id is required (letters, digits, dash and underscore, at most 64 characters).';
        }

        $path = $this->stringList($input['path'] ?? [], 'input.path', self::ENTITY_PATTERN, 6, $errors);
        $relations = $this->stringList($input['relations'] ?? [], 'input.relations', self::RELATION_PATTERN, 6, $errors);

        if ($relations !== [] && count($relations) !== count($path)) {
            $errors['input.relations'][] = 'input.relations needs exactly one relation for each hop in input.path.';
        }

        $depth = $input['max_depth'] ?? 2;
        if (! is_int($depth) || $depth < 1 || $depth > TraversalSpec::MAX_ALLOWED_DEPTH) {
            $errors['input.max_depth'][] = 'input.max_depth must be a whole number from 1 to ' . TraversalSpec::MAX_ALLOWED_DEPTH . '.';
            $depth = 2;
        }

        $limit = $input['limit'] ?? 50;
        if (! is_int($limit) || $limit < 1 || $limit > TraversalSpec::MAX_ALLOWED_LIMIT) {
            $errors['input.limit'][] = 'input.limit must be a whole number from 1 to ' . TraversalSpec::MAX_ALLOWED_LIMIT . '.';
            $limit = 50;
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        // Numeric ids are looked up as numbers: the ontology's primary keys are integers almost everywhere.
        $start = ctype_digit($idText) ? (int) $idText : $idText;

        return new TraversalSpec(
            startEntityKey: $entity,
            startId: $start,
            path: $path,
            relations: $relations,
            maxDepth: $depth,
            limitPerHop: $limit,
            // The graph is an optimisation the engine already falls back from; the caller never picks the store.
            preferGraph: true,
        );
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
        $this->rejectUnknown($value, ['entity', 'id'], 'input.subject', $errors);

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

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<int, string>
     */
    private function stringList(mixed $value, string $field, string $pattern, int $max, array &$errors): array
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            $errors[$field][] = $field . ' must be a list.';

            return [];
        }

        if (count($value) > $max) {
            $errors[$field][] = $field . ' may hold at most ' . $max . ' items.';

            return [];
        }

        foreach ($value as $item) {
            if (! is_string($item) || preg_match($pattern, $item) !== 1) {
                $errors[$field][] = $field . ' has an item that is not a valid name.';

                return [];
            }
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<int, string>  $allowed
     * @param  array<string, array<int, string>>  $errors
     */
    private function rejectUnknown(array $value, array $allowed, string $where, array &$errors): void
    {
        $unknown = array_diff(array_keys($value), $allowed);

        if ($unknown !== []) {
            $errors[$where][] = $where . ' has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }
    }
}
