<?php

namespace App\Domain\Intelligence\Gateway;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Versioning and deprecation headers for the gateway (policy: docs/intelligence-api/README.md, "Versioning and deprecation").
 *
 * Every response says which API version answered. An endpoint (or the whole version, `*`) that has a deprecation entry in
 * config/intelligence.php also says so, with the standard headers a client can act on:
 *
 *   Deprecation: @<unix time>                       RFC 9745, only once the deprecation date has passed
 *   Sunset: <HTTP date>                             RFC 8594, announced as soon as a date is set
 *   Link: <url>; rel="deprecation", <url>; rel="successor-version"
 *
 * Headers only: nothing here refuses or changes a call. Removing an endpoint is a deliberate release, not a clock firing.
 * A malformed config entry is ignored (the headers are then simply absent), because a typo in a date must never take the API down.
 */
final class ApiVersioning
{
    public const VERSION_HEADER = 'X-Intelligence-Api-Version';

    public const DEFAULT_VERSION = 'v1';

    /**
     * @param  array<string, mixed>  $config  The `intelligence.versioning` block.
     * @return array<string, string> header name => value
     */
    public static function headers(string $endpoint, array $config, ?int $now = null): array
    {
        $now ??= time();
        $version = is_string($config['version'] ?? null) && preg_match('/^v[0-9]+$/D', $config['version']) === 1 ? $config['version'] : self::DEFAULT_VERSION;
        $headers = [self::VERSION_HEADER => $version];

        $entry = self::entry($endpoint, (array) ($config['deprecations'] ?? []));
        if ($entry === null) {
            return $headers;
        }

        if ($entry['deprecated_at'] !== null && $entry['deprecated_at'] <= $now) {
            $headers['Deprecation'] = '@' . $entry['deprecated_at'];
        }

        if ($entry['sunset'] !== null) {
            $headers['Sunset'] = gmdate('D, d M Y H:i:s', $entry['sunset']) . ' GMT';
        }

        $links = [];
        foreach (['link' => 'deprecation', 'successor' => 'successor-version'] as $key => $rel) {
            if ($entry[$key] !== null) {
                $links[] = '<' . $entry[$key] . '>; rel="' . $rel . '"';
            }
        }
        if ($links !== []) {
            $headers['Link'] = implode(', ', $links);
        }

        return $headers;
    }

    /**
     * The entry that applies to an endpoint: its own, else the whole version's (`*`). Null when there is none or it is not valid.
     *
     * @param  array<string, mixed>  $deprecations
     * @return array{deprecated_at: ?int, sunset: ?int, link: ?string, successor: ?string}|null
     */
    private static function entry(string $endpoint, array $deprecations): ?array
    {
        $raw = $deprecations[$endpoint] ?? $deprecations['*'] ?? null;
        if (! is_array($raw)) {
            return null;
        }

        $deprecatedAt = self::date($raw['deprecated_at'] ?? null);
        $sunset = self::date($raw['sunset'] ?? null);

        // A date that was given but cannot be read, or a sunset that is not after the deprecation: do not guess, say nothing.
        if ((isset($raw['deprecated_at']) && $deprecatedAt === null) || (isset($raw['sunset']) && $sunset === null)) {
            return null;
        }
        if ($deprecatedAt !== null && $sunset !== null && $sunset <= $deprecatedAt) {
            return null;
        }
        if ($deprecatedAt === null && $sunset === null) {
            return null;
        }

        return [
            'deprecated_at' => $deprecatedAt,
            'sunset' => $sunset,
            'link' => self::url($raw['link'] ?? null),
            'successor' => self::url($raw['successor'] ?? null),
        ];
    }

    /** A calendar date (Y-m-d, UTC, start of day) as a unix time. */
    private static function date(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date->getTimestamp() : null;
    }

    /** Only an absolute http(s) URL with nothing that could break out of a Link header. */
    private static function url(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('~^https?://[^\s<>",;]+$~D', $value) !== 1) {
            return null;
        }

        return $value;
    }
}
