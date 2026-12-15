<?php

namespace App\Mcp;

use Illuminate\Validation\ValidationException;

/**
 * Enforces on the server what a tool's published `inputSchema` already promises clients.
 *
 * Until now the schema was only advice: nothing server-side rejected an unknown argument, a wrong type, an out-of-range number or a
 * missing required field, and each tool cast its own input however it liked. This checks the subset of JSON Schema the tools use —
 * `type`, `required`, `enum`, `minimum`/`maximum`, `minLength`/`maxLength`, `maxItems`, `items.type`, and `additionalProperties: false`.
 *
 * Deliberately lenient where callers legitimately differ: a null argument counts as "not given", an integer may arrive as a digit
 * string, a boolean as 0/1 or "true"/"false", a string as a number. It never rewrites the arguments; it only accepts or rejects them.
 */
final class ToolInputValidator
{
    /**
     * @param  array<string, mixed>  $schema  the tool's input schema
     * @param  array<string|int, mixed>  $arguments
     *
     * @throws ValidationException
     */
    public static function validate(array $schema, array $arguments): void
    {
        if ($arguments !== [] && array_is_list($arguments)) {
            throw ValidationException::withMessages(['arguments' => ['Arguments must be an object of named values, not a list.']]);
        }

        $properties = (array) ($schema['properties'] ?? []);
        $errors = [];

        if (($schema['additionalProperties'] ?? true) === false) {
            foreach (array_keys($arguments) as $key) {
                if (! array_key_exists((string) $key, $properties)) {
                    $errors["arguments.{$key}"][] = "The argument '{$key}' is not accepted by this tool.";
                }
            }
        }

        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (! array_key_exists($name, $arguments) || $arguments[$name] === null || $arguments[$name] === '') {
                $errors["arguments.{$name}"][] = "The argument '{$name}' is required.";
            }
        }

        foreach ($properties as $name => $rules) {
            if (! array_key_exists($name, $arguments) || $arguments[$name] === null || ! is_array($rules)) {
                continue;
            }
            foreach (self::check($arguments[$name], $rules) as $message) {
                $errors["arguments.{$name}"][] = "'{$name}' {$message}";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $rules @return array<int, string> */
    private static function check(mixed $value, array $rules): array
    {
        $out = [];
        $type = $rules['type'] ?? null;

        if (is_array($type)) {
            $type = collect($type)->first(fn ($t) => $t !== 'null');
        }

        $ok = match ($type) {
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
            'boolean' => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true),
            'string' => is_string($value) || is_int($value) || is_float($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value),
            default => true,
        };

        if (! $ok) {
            return ["must be of type {$type}."];
        }

        // A nested object is held to its own declared properties too (unknown keys, required ones, types), so a tool's nested input
        // cannot carry anything its schema does not name.
        if ($type === 'object' && isset($rules['properties']) && (is_array($rules['properties']) || is_object($rules['properties']))) {
            if ($value !== [] && array_is_list($value)) {
                return ['must be an object of named values.'];
            }
            try {
                self::validate(['properties' => (array) $rules['properties'], 'required' => $rules['required'] ?? [], 'additionalProperties' => $rules['additionalProperties'] ?? true], $value);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $messages) {
                    foreach ($messages as $message) {
                        $out[] = $message;
                    }
                }
            }
        }

        if (in_array($type, ['integer', 'number'], true)) {
            $n = $value + 0;
            if (isset($rules['minimum']) && $n < $rules['minimum']) {
                $out[] = "must be at least {$rules['minimum']}.";
            }
            if (isset($rules['maximum']) && $n > $rules['maximum']) {
                $out[] = "must be at most {$rules['maximum']}.";
            }
        }

        if ($type === 'string') {
            $len = mb_strlen((string) $value);
            if (isset($rules['maxLength']) && $len > $rules['maxLength']) {
                $out[] = "must be at most {$rules['maxLength']} characters.";
            }
            if (isset($rules['minLength']) && $len < $rules['minLength']) {
                $out[] = "must be at least {$rules['minLength']} characters.";
            }
        }

        if (isset($rules['enum']) && is_array($rules['enum']) && ! in_array($value, $rules['enum'], false)) {
            $out[] = 'must be one of: ' . implode(', ', array_map('strval', $rules['enum'])) . '.';
        }

        if ($type === 'array') {
            if (isset($rules['maxItems']) && count($value) > $rules['maxItems']) {
                $out[] = "may have at most {$rules['maxItems']} items.";
            }
            $itemType = $rules['items']['type'] ?? null;
            if (is_string($itemType)) {
                foreach ($value as $i => $item) {
                    if ($item !== null && self::check($item, ['type' => $itemType]) !== []) {
                        $out[] = "item {$i} must be of type {$itemType}.";
                        break;
                    }
                }
            }
        }

        return $out;
    }
}
