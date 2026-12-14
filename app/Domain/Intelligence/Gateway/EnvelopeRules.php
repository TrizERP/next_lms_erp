<?php

namespace App\Domain\Intelligence\Gateway;

/**
 * Validates the request envelope exactly as docs/intelligence-api/openapi.yaml (RequestEnvelope,
 * UserContext, RequestOptions) describes it.
 *
 * Plain PHP rather than the framework validator so the contract can be tested without booting an
 * application, and so a rule change here is a visible diff against the spec. Every problem is collected, not
 * just the first, and returned keyed by field the way the rest of the API reports validation errors.
 */
final class EnvelopeRules
{
    public const ROLES = ['student', 'staff', 'admin', 'system'];

    // The D modifier makes `$` mean end of string only; without it a trailing newline would pass.
    private const TENANT_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';
    private const MODULE_PATTERN = '/^[a-z0-9_-]{2,64}$/D';
    private const TASK_PATTERN = '/^[a-z0-9_]{2,64}$/D';
    private const USER_ID_PATTERN = '/^[A-Za-z0-9_.@:-]{1,64}$/D';

    /**
     * @param  array<string, mixed>  $body
     * @param  array<int, string>  $products  The product names the API accepts.
     *
     * @throws GatewayException validation_failed, listing every problem
     */
    public function parse(array $body, string $traceId, array $products): Envelope
    {
        $errors = [];

        $tenant = $this->scalarString($body['tenant_id'] ?? null);
        if ($tenant === null || preg_match(self::TENANT_PATTERN, $tenant) !== 1) {
            $errors['tenant_id'][] = 'tenant_id is required (1 to 64 letters, digits, dash or underscore).';
        }

        $product = $body['product'] ?? null;
        if (! is_string($product) || ! in_array($product, $products, true)) {
            $errors['product'][] = 'product must be one of: ' . implode(', ', $products) . '.';
        }

        $module = $body['module'] ?? null;
        if (! is_string($module) || preg_match(self::MODULE_PATTERN, $module) !== 1) {
            $errors['module'][] = 'module is required (2 to 64 lower-case letters, digits, dash or underscore).';
        }

        $taskType = $body['task_type'] ?? null;
        if (! is_string($taskType) || preg_match(self::TASK_PATTERN, $taskType) !== 1) {
            $errors['task_type'][] = 'task_type is required (2 to 64 lower-case letters, digits or underscore).';
        }

        $userContext = $this->userContext($body['user_context'] ?? null, $errors);
        $options = $this->options($body['options'] ?? null, $errors);

        $input = $body['input'] ?? [];
        if (! is_array($input)) {
            $errors['input'][] = 'input must be an object.';
            $input = [];
        }

        if ($errors !== []) {
            throw GatewayException::validationFailed($errors);
        }

        return new Envelope($tenant, $product, $module, $userContext, $taskType, $traceId, $options, $input);
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{user_id: string, role: string, locale: ?string, academic_year: ?string, term_id: ?string}
     */
    private function userContext(mixed $value, array &$errors): array
    {
        $empty = ['user_id' => '', 'role' => '', 'locale' => null, 'academic_year' => null, 'term_id' => null];

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['user_context'][] = 'user_context is required and must be an object.';

            return $empty;
        }

        $userId = $this->scalarString($value['user_id'] ?? null);
        if ($userId === null || preg_match(self::USER_ID_PATTERN, $userId) !== 1) {
            $errors['user_context.user_id'][] = 'user_context.user_id is required (1 to 64 characters).';
        }

        $role = $value['role'] ?? null;
        if (! is_string($role) || ! in_array($role, self::ROLES, true)) {
            $errors['user_context.role'][] = 'user_context.role must be one of: ' . implode(', ', self::ROLES) . '.';
        }

        $unknown = array_diff(array_keys($value), ['user_id', 'role', 'locale', 'academic_year', 'term_id']);
        if ($unknown !== []) {
            // user_context is the minimum needed to apply role rules. Extra keys are how personal data creeps in.
            $errors['user_context'][] = 'user_context has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        $optional = [];
        foreach (['locale' => 16, 'academic_year' => 9, 'term_id' => 16] as $key => $max) {
            $text = $this->scalarString($value[$key] ?? null);
            if (isset($value[$key]) && ($text === null || mb_strlen($text) > $max)) {
                $errors["user_context.{$key}"][] = "user_context.{$key} must be a string of at most {$max} characters.";
            }
            $optional[$key] = $text;
        }

        return [
            'user_id' => $userId ?? '',
            'role' => is_string($role) ? $role : '',
            'locale' => $optional['locale'],
            'academic_year' => $optional['academic_year'],
            'term_id' => $optional['term_id'],
        ];
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array{async: bool, include_sources: bool, language: ?string}
     */
    private function options(mixed $value, array &$errors): array
    {
        $options = ['async' => false, 'include_sources' => true, 'language' => null];

        if ($value === null) {
            return $options;
        }

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors['options'][] = 'options must be an object.';

            return $options;
        }

        foreach (['async', 'include_sources'] as $flag) {
            if (array_key_exists($flag, $value)) {
                if (! is_bool($value[$flag])) {
                    $errors["options.{$flag}"][] = "options.{$flag} must be true or false.";
                } else {
                    $options[$flag] = $value[$flag];
                }
            }
        }

        if (array_key_exists('language', $value)) {
            if (! is_string($value['language']) || mb_strlen($value['language']) > 16) {
                $errors['options.language'][] = 'options.language must be a string of at most 16 characters.';
            } else {
                $options['language'] = $value['language'];
            }
        }

        $unknown = array_diff(array_keys($value), ['async', 'include_sources', 'language']);
        if ($unknown !== []) {
            $errors['options'][] = 'options has unsupported fields: ' . implode(', ', array_map('strval', $unknown)) . '.';
        }

        return $options;
    }

    /** A string, or an integer taken as one (JSON clients send tenant and user ids both ways). */
    private function scalarString(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
