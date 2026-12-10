<?php

namespace Tests\Unit\Intelligence;

use App\Domain\Intelligence\Auth\InvalidServiceToken;
use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Auth\ServiceTokenIssuer;
use App\Domain\Intelligence\Auth\ServiceTokenVerifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ServiceTokenTest extends TestCase
{
    private const SECRET = 'unit-test-secret-not-used-anywhere-else';
    private const NOW = 1_800_000_000;

    private function issuer(?string $secret = self::SECRET, int $maxTtl = 86400): ServiceTokenIssuer
    {
        return new ServiceTokenIssuer($secret, 'scholar-intelligence', $maxTtl, ['k12', 'g2g', 'eb']);
    }

    private function verifier(?string $secret = self::SECRET, int $maxTtl = 86400): ServiceTokenVerifier
    {
        return new ServiceTokenVerifier($secret, 'scholar-intelligence', $maxTtl, 30, ['k12', 'g2g', 'eb']);
    }

    private function token(array $override = []): string
    {
        return $this->issuer()->issue(
            $override['product'] ?? 'g2g',
            $override['user'] ?? 9001,
            $override['tenants'] ?? [41, 42],
            $override['ttl'] ?? 3600,
            $override['client'] ?? null,
            self::NOW,
        );
    }

    /** Re-signs arbitrary claims, so a test can build tokens the issuer itself would refuse to make. */
    private function forge(array $claims, string $secret = self::SECRET, string $alg = 'HS256'): string
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $input = $b64(json_encode(['alg' => $alg, 'typ' => 'JWT'])) . '.' . $b64(json_encode($claims));

        return $input . '.' . $b64(hash_hmac('sha256', $input, $secret, true));
    }

    private function goodClaims(array $override = []): array
    {
        return $override + [
            'typ' => 'service', 'iss' => 'scholar-intelligence', 'product' => 'g2g', 'id' => 9001,
            'tenants' => [41], 'iat' => self::NOW, 'exp' => self::NOW + 3600,
        ];
    }

    private function assertRejected(string $jwt, ?string $reasonContains = null): void
    {
        try {
            $this->verifier()->verify($jwt, self::NOW);
            $this->fail('The token should have been refused.');
        } catch (InvalidServiceToken $e) {
            if ($reasonContains !== null) {
                $this->assertStringContainsString($reasonContains, $e->reason);
            }
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_valid_token_becomes_a_service_principal_for_its_tenants_only(): void
    {
        $principal = $this->verifier()->verify($this->token(['client' => 7]), self::NOW);

        $this->assertSame(Principal::SERVICE, $principal->kind);
        $this->assertSame('g2g', $principal->product);
        $this->assertSame(9001, $principal->userId);
        $this->assertSame([41, 42], $principal->allowedTenants);
        $this->assertSame('41,42', $principal->auth['sub_institute_id']);
        $this->assertSame(7, $principal->auth['client_id']);
    }

    public function test_a_service_token_can_never_be_a_super_admin_or_a_student(): void
    {
        $principal = $this->verifier()->verify($this->token(), self::NOW);

        // is_admin = 2 is the level that skips the tenant allow-list in McpContextResolver.
        $this->assertFalse($principal->superAdmin);
        $this->assertSame(0, $principal->auth['is_admin']);
        $this->assertFalse($principal->auth['is_student']);
    }

    public function test_a_token_claiming_admin_level_still_gets_none(): void
    {
        $principal = $this->verifier()->verify($this->forge($this->goodClaims(['is_admin' => 2, 'role' => 'admin'])), self::NOW);

        $this->assertSame(0, $principal->auth['is_admin']);
        $this->assertSame('staff', $principal->auth['role']);
    }

    public function test_a_tampered_payload_is_refused(): void
    {
        [$h, $p, $s] = explode('.', $this->token());
        $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        $claims['tenants'] = [41, 42, 43];
        $evil = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        $this->assertRejected("{$h}.{$evil}.{$s}", 'signature');
    }

    public function test_a_token_signed_with_another_secret_is_refused(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(), 'the-user-jwt-secret'), 'signature');
    }

    public function test_the_none_algorithm_and_other_algorithms_are_refused(): void
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $unsigned = $b64(json_encode(['alg' => 'none', 'typ' => 'JWT'])) . '.' . $b64(json_encode($this->goodClaims())) . '.';

        $this->assertRejected($unsigned);
        $this->assertRejected($this->forge($this->goodClaims(), self::SECRET, 'HS512'), 'algorithm');
    }

    public function test_an_expired_token_is_refused_but_clock_skew_within_leeway_is_not(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(['exp' => self::NOW - 31, 'iat' => self::NOW - 3600])), 'expired');

        $principal = $this->verifier()->verify($this->forge($this->goodClaims(['exp' => self::NOW - 10, 'iat' => self::NOW - 3600])), self::NOW);
        $this->assertSame('g2g', $principal->product);
    }

    public function test_a_token_issued_in_the_future_is_refused(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(['iat' => self::NOW + 600, 'exp' => self::NOW + 4200])), 'future');
    }

    public function test_a_lifetime_longer_than_the_configured_maximum_is_refused_even_when_signed(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(['exp' => self::NOW + 86401])), 'lifetime');
    }

    public function test_the_wrong_issuer_type_product_or_user_is_refused(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(['iss' => 'someone-else'])), 'issuer');
        $this->assertRejected($this->forge($this->goodClaims(['typ' => 'user'])), 'typ');
        $this->assertRejected($this->forge($this->goodClaims(['product' => 'all'])), 'product');
        $this->assertRejected($this->forge($this->goodClaims(['id' => 0])), 'id');
        $this->assertRejected($this->forge($this->goodClaims(['id' => '9001'])), 'id');
    }

    public function test_tenant_claims_must_be_a_non_empty_list_of_positive_integers(): void
    {
        $this->assertRejected($this->forge($this->goodClaims(['tenants' => []])), 'tenants');
        $this->assertRejected($this->forge($this->goodClaims(['tenants' => '41'])), 'tenants');
        $this->assertRejected($this->forge($this->goodClaims(['tenants' => [41, -1]])), 'tenant');
        $this->assertRejected($this->forge($this->goodClaims(['tenants' => ['41']])), 'tenant');
        $this->assertRejected($this->forge($this->goodClaims(['tenants' => ['a' => 41]])), 'tenants');
    }

    public function test_with_no_secret_configured_no_service_token_is_accepted(): void
    {
        $this->expectException(InvalidServiceToken::class);

        $this->verifier(null)->verify($this->token(), self::NOW);
    }

    public function test_garbage_is_refused_without_an_exception_of_any_other_kind(): void
    {
        foreach (['', 'abc', 'a.b', 'a.b.c', '....', 'eyJ.eyJ.eyJ'] as $junk) {
            $this->assertRejected($junk);
        }
    }

    public function test_claimed_type_is_read_without_trusting_it(): void
    {
        $this->assertSame('service', ServiceTokenVerifier::claimedType($this->token()));
        $this->assertNull(ServiceTokenVerifier::claimedType('not-a-jwt'));
        // A forged type routes a token to the service verifier, which then rejects it on signature.
        $this->assertSame('service', ServiceTokenVerifier::claimedType($this->forge($this->goodClaims(), 'wrong')));
    }

    public function test_the_issuer_refuses_what_the_verifier_would_refuse(): void
    {
        foreach ([
            fn () => $this->issuer(null)->issue('g2g', 1, [1], 3600),
            fn () => $this->issuer()->issue('all', 1, [1], 3600),
            fn () => $this->issuer()->issue('g2g', 0, [1], 3600),
            fn () => $this->issuer()->issue('g2g', 1, [], 3600),
            fn () => $this->issuer()->issue('g2g', 1, [0], 3600),
            fn () => $this->issuer()->issue('g2g', 1, [1], 59),
            fn () => $this->issuer()->issue('g2g', 1, [1], 86401),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The issuer should have refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_duplicate_tenants_are_collapsed(): void
    {
        $principal = $this->verifier()->verify($this->token(['tenants' => [41, 41, 42]]), self::NOW);

        $this->assertSame([41, 42], $principal->allowedTenants);
    }

    // ---- secret rotation ---------------------------------------------------

    private const OLD_SECRET = 'retiring-secret-that-is-long-enough-0123456789';

    private function rotatingVerifier(?string $current = self::SECRET, array $previous = [self::OLD_SECRET]): ServiceTokenVerifier
    {
        return new ServiceTokenVerifier($current, 'scholar-intelligence', 86400, 30, ['k12', 'g2g', 'eb'], $previous);
    }

    public function test_during_rotation_tokens_signed_with_the_current_and_the_retiring_secret_both_verify(): void
    {
        $verifier = $this->rotatingVerifier();
        $oldToken = $this->forge($this->goodClaims(), self::OLD_SECRET);
        $newToken = $this->token();

        $this->assertSame(9001, $verifier->verify($oldToken, self::NOW)->userId);
        $this->assertSame(9001, $verifier->verify($newToken, self::NOW)->userId);
    }

    public function test_once_the_retiring_secret_is_removed_its_tokens_are_refused(): void
    {
        $oldToken = $this->forge($this->goodClaims(), self::OLD_SECRET);

        $this->expectException(InvalidServiceToken::class);
        $this->expectExceptionMessage('signature does not match');
        $this->rotatingVerifier(self::SECRET, [])->verify($oldToken, self::NOW);
    }

    public function test_a_secret_that_was_never_configured_is_refused_during_rotation(): void
    {
        $stranger = $this->forge($this->goodClaims(), 'a-third-secret-that-was-never-configured-00');

        $this->expectException(InvalidServiceToken::class);
        $this->rotatingVerifier()->verify($stranger, self::NOW);
    }

    public function test_a_retiring_secret_does_not_switch_service_tokens_on_when_no_current_secret_is_set(): void
    {
        $oldToken = $this->forge($this->goodClaims(), self::OLD_SECRET);

        foreach ([null, ''] as $current) {
            try {
                $this->rotatingVerifier($current)->verify($oldToken, self::NOW);
                $this->fail('Service tokens must stay off without a current secret.');
            } catch (InvalidServiceToken $e) {
                $this->assertSame('service tokens are not enabled', $e->reason);
            }
        }
    }

    public function test_a_blank_retiring_secret_is_never_a_valid_key(): void
    {
        // An empty string would make HMAC(key = '') verifiable by anyone.
        $forged = $this->forge($this->goodClaims(), '');

        $this->expectException(InvalidServiceToken::class);
        $this->rotatingVerifier(self::SECRET, ['', '  ', self::OLD_SECRET])->verify($forged, self::NOW);
    }

    public function test_the_issuer_signs_with_the_current_secret_only(): void
    {
        $token = $this->token();

        $this->expectException(InvalidServiceToken::class);
        // A verifier that knows only the retiring secret does not accept what the issuer produced.
        $this->rotatingVerifier(self::OLD_SECRET, [])->verify($token, self::NOW);
    }
}
