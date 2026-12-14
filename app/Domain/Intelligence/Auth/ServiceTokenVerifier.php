<?php

namespace App\Domain\Intelligence\Auth;

/**
 * Verifies a product service token: an HS256 JWT signed with the intelligence service secret.
 *
 * Written against the JWT spec directly instead of reusing the user-token library, for two reasons that
 * matter here: the secret must be a different one (a leaked browser-side secret must not mint a product
 * token), and the claims are different (`product`, `tenants`, a bounded lifetime).
 *
 * What is refused: any algorithm other than HS256 (so `none` and key-confusion tricks fail), a bad
 * signature, a wrong issuer, an expired or not-yet-valid token, a lifetime longer than the configured
 * maximum, a missing product, tenant list or user id. No secret configured means no service token is ever
 * accepted.
 */
final class ServiceTokenVerifier
{
    public const TYPE = 'service';
    public const MAX_TENANTS = 500;

    /**
     * @param  array<int, string>  $products  Accepted product names.
     * @param  array<int, string>  $previousSecrets  Secrets that are being retired: a token signed with one still verifies,
     *                                               but the issuer never signs with it. Only consulted while a current secret is set.
     */
    public function __construct(
        private readonly ?string $secret,
        private readonly string $issuer,
        private readonly int $maxTtlSeconds,
        private readonly int $leewaySeconds,
        private readonly array $products,
        private readonly array $previousSecrets = [],
    ) {
    }

    /**
     * Secret rotation: the current secret and any retiring ones are ALL tried (no early exit, so the time taken does not say which
     * one matched). A retiring secret is a token-forging key for as long as it is listed, so it is removed once every token signed
     * with it has expired (at most `max_ttl_seconds` after the switch).
     */
    private function signedByAcceptedSecret(string $signingInput, string $signature): bool
    {
        $accepted = false;

        foreach (array_merge([(string) $this->secret], $this->previousSecrets) as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }

            if (hash_equals(hash_hmac('sha256', $signingInput, $candidate, true), $signature)) {
                $accepted = true;
            }
        }

        return $accepted;
    }

    /**
     * Which kind of token this is, read WITHOUT trusting it. Used only to choose the verifier; the chosen
     * verifier does the real checking, so a forged `typ` buys an attacker nothing.
     */
    public static function claimedType(string $jwt): ?string
    {
        $payload = self::decodeSegment(explode('.', $jwt)[1] ?? '');

        return is_array($payload) && isset($payload['typ']) && is_string($payload['typ']) ? $payload['typ'] : null;
    }

    /**
     * @throws InvalidServiceToken
     */
    public function verify(string $jwt, ?int $now = null): Principal
    {
        if ($this->secret === null || $this->secret === '') {
            throw new InvalidServiceToken('service tokens are not enabled');
        }

        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new InvalidServiceToken('not a three-part token');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $header = self::decodeSegment($encodedHeader);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            throw new InvalidServiceToken('algorithm is not HS256');
        }

        $signature = self::base64UrlDecode($encodedSignature);
        if ($signature === null || ! $this->signedByAcceptedSecret($encodedHeader . '.' . $encodedPayload, $signature)) {
            throw new InvalidServiceToken('signature does not match');
        }

        $claims = self::decodeSegment($encodedPayload);
        if (! is_array($claims)) {
            throw new InvalidServiceToken('payload is not an object');
        }

        return $this->principalFrom($claims, $now ?? time());
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function principalFrom(array $claims, int $now): Principal
    {
        if (($claims['typ'] ?? null) !== self::TYPE) {
            throw new InvalidServiceToken('typ is not service');
        }

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new InvalidServiceToken('issuer mismatch');
        }

        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (! is_int($iat) || ! is_int($exp)) {
            throw new InvalidServiceToken('iat and exp are required integers');
        }

        if ($exp < $now - $this->leewaySeconds) {
            throw new InvalidServiceToken('token has expired');
        }

        if ($iat > $now + $this->leewaySeconds) {
            throw new InvalidServiceToken('token is issued in the future');
        }

        if (isset($claims['nbf']) && (! is_int($claims['nbf']) || $claims['nbf'] > $now + $this->leewaySeconds)) {
            throw new InvalidServiceToken('token is not valid yet');
        }

        if ($exp - $iat > $this->maxTtlSeconds || $exp <= $iat) {
            throw new InvalidServiceToken('lifetime is outside the allowed range');
        }

        $product = $claims['product'] ?? null;
        if (! is_string($product) || ! in_array($product, $this->products, true)) {
            throw new InvalidServiceToken('product is not recognised');
        }

        // The id of the product's service account. McpAuth refuses an id that is not positive, and audit
        // rows need a named actor.
        $userId = $claims['id'] ?? null;
        if (! is_int($userId) || $userId <= 0) {
            throw new InvalidServiceToken('id must be a positive integer');
        }

        $tenants = $claims['tenants'] ?? null;
        if (! is_array($tenants) || $tenants === [] || ! array_is_list($tenants) || count($tenants) > self::MAX_TENANTS) {
            throw new InvalidServiceToken('tenants must be a non-empty list');
        }
        foreach ($tenants as $tenant) {
            if (! is_int($tenant) || $tenant <= 0) {
                throw new InvalidServiceToken('every tenant must be a positive integer');
            }
        }

        $clientId = $claims['client_id'] ?? null;

        // Never is_admin = 2: that level skips the tenant allow-list in McpContextResolver. A product
        // token can only ever reach the tenants it names.
        return new Principal(
            kind: Principal::SERVICE,
            userId: $userId,
            product: $product,
            allowedTenants: array_values(array_unique($tenants)),
            superAdmin: false,
            auth: [
                'user_id' => $userId,
                'sub_institute_id' => implode(',', $tenants),
                'is_admin' => 0,
                'is_student' => false,
                'user_profile_id' => null,
                'client_id' => is_int($clientId) ? $clientId : null,
                'role' => 'staff',
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeSegment(string $segment): ?array
    {
        $json = self::base64UrlDecode($segment);
        if ($json === null) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
