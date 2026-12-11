<?php

namespace App\Domain\Intelligence\Auth;

use InvalidArgumentException;

/**
 * Mints a product service token. Used by the `intelligence:issue-token` command, and by tests.
 *
 * The product's own backend holds the token and sends it as a bearer. Anyone holding it can act for
 * every tenant it lists until it expires, so it is shown once by the command and never stored here.
 */
final class ServiceTokenIssuer
{
    /**
     * @param  array<int, string>  $products
     */
    public function __construct(
        private readonly ?string $secret,
        private readonly string $issuer,
        private readonly int $maxTtlSeconds,
        private readonly array $products,
    ) {
    }

    /**
     * @param  array<int, int>  $tenants
     *
     * @throws InvalidArgumentException
     */
    public function issue(string $product, int $userId, array $tenants, int $ttlSeconds, ?int $clientId = null, ?int $now = null): string
    {
        if ($this->secret === null || $this->secret === '') {
            throw new InvalidArgumentException('INTELLIGENCE_SERVICE_JWT_SECRET is not set.');
        }

        if (! in_array($product, $this->products, true)) {
            throw new InvalidArgumentException('Unknown product: ' . $product . '.');
        }

        if ($userId <= 0) {
            throw new InvalidArgumentException('The service account user id must be a positive integer.');
        }

        $tenants = array_values(array_unique(array_map('intval', $tenants)));
        if ($tenants === [] || in_array(0, $tenants, true) || min($tenants) < 0 || count($tenants) > ServiceTokenVerifier::MAX_TENANTS) {
            throw new InvalidArgumentException('Give between 1 and ' . ServiceTokenVerifier::MAX_TENANTS . ' positive tenant ids.');
        }

        if ($ttlSeconds < 60 || $ttlSeconds > $this->maxTtlSeconds) {
            throw new InvalidArgumentException('The lifetime must be between 60 seconds and ' . $this->maxTtlSeconds . ' seconds.');
        }

        $now ??= time();
        $claims = [
            'typ' => ServiceTokenVerifier::TYPE,
            'iss' => $this->issuer,
            'product' => $product,
            'id' => $userId,
            'tenants' => $tenants,
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
            'jti' => bin2hex(random_bytes(8)),
        ];
        if ($clientId !== null) {
            $claims['client_id'] = $clientId;
        }

        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $signingInput = $encode(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . $encode($claims);
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $signingInput, $this->secret, true)), '+/', '-_'), '=');

        return $signingInput . '.' . $signature;
    }
}
