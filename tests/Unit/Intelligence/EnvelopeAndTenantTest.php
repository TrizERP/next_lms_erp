<?php

namespace Tests\Unit\Intelligence;

use App\Domain\Intelligence\Auth\Principal;
use App\Domain\Intelligence\Auth\TenantResolver;
use App\Domain\Intelligence\Gateway\EnvelopeRules;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\TraceId;
use PHPUnit\Framework\TestCase;

class EnvelopeAndTenantTest extends TestCase
{
    private const PRODUCTS = ['k12', 'g2g', 'eb'];

    private function body(array $override = []): array
    {
        return $override + [
            'tenant_id' => '41',
            'product' => 'k12',
            'module' => 'fees',
            'user_context' => ['user_id' => '1207', 'role' => 'staff', 'locale' => 'en'],
            'task_type' => 'generate_text',
            'input' => ['mode' => 'completion'],
        ];
    }

    private function errorsOf(callable $parse): array
    {
        try {
            $parse();
            $this->fail('Validation should have failed.');
        } catch (GatewayException $e) {
            $this->assertSame('validation_failed', $e->errorCode);
            $this->assertSame(422, $e->status);

            return $e->errors ?? [];
        }
    }

    private function principal(array $tenants, bool $super = false, string $kind = Principal::SERVICE): Principal
    {
        return new Principal($kind, 9001, $kind === Principal::SERVICE ? 'g2g' : null, $tenants, $super, ['role' => 'staff']);
    }

    // ---- envelope ----------------------------------------------------------

    public function test_a_valid_envelope_parses_with_defaults(): void
    {
        $envelope = (new EnvelopeRules())->parse($this->body(), 'trace-abcdef12', self::PRODUCTS);

        $this->assertSame('41', $envelope->tenantId);
        $this->assertSame('k12', $envelope->product);
        $this->assertSame('fees', $envelope->module);
        $this->assertSame('staff', $envelope->userContext['role']);
        $this->assertSame('trace-abcdef12', $envelope->traceId);
        $this->assertSame(['async' => false, 'include_sources' => true, 'language' => null], $envelope->options);
    }

    public function test_numeric_ids_are_accepted_as_strings(): void
    {
        $body = $this->body(['tenant_id' => 41, 'user_context' => ['user_id' => 1207, 'role' => 'staff']]);

        $envelope = (new EnvelopeRules())->parse($body, 'trace-abcdef12', self::PRODUCTS);

        $this->assertSame('41', $envelope->tenantId);
        $this->assertSame('1207', $envelope->userContext['user_id']);
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        $errors = $this->errorsOf(fn () => (new EnvelopeRules())->parse([], 'trace-abcdef12', self::PRODUCTS));

        foreach (['tenant_id', 'product', 'module', 'task_type', 'user_context'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
    }

    public function test_product_must_be_one_the_api_accepts(): void
    {
        foreach (['all', 'shared', 'people_competency', 'K12', 7] as $bad) {
            $errors = $this->errorsOf(fn () => (new EnvelopeRules())->parse($this->body(['product' => $bad]), 'trace-abcdef12', self::PRODUCTS));
            $this->assertArrayHasKey('product', $errors, 'product ' . json_encode($bad) . ' must be refused');
        }
    }

    public function test_user_context_carries_only_what_the_contract_allows(): void
    {
        $body = $this->body(['user_context' => ['user_id' => '1', 'role' => 'staff', 'email' => 'a@b.example', 'name' => 'A B']]);

        $errors = $this->errorsOf(fn () => (new EnvelopeRules())->parse($body, 'trace-abcdef12', self::PRODUCTS));

        $this->assertStringContainsString('email', $errors['user_context'][0]);
    }

    public function test_the_role_and_option_types_are_checked(): void
    {
        $errors = $this->errorsOf(fn () => (new EnvelopeRules())->parse(
            $this->body(['user_context' => ['user_id' => '1', 'role' => 'root'], 'options' => ['async' => 'yes', 'extra' => 1]]),
            'trace-abcdef12',
            self::PRODUCTS
        ));

        $this->assertArrayHasKey('user_context.role', $errors);
        $this->assertArrayHasKey('options.async', $errors);
        $this->assertArrayHasKey('options', $errors);
    }

    public function test_module_task_and_tenant_patterns_are_enforced(): void
    {
        $errors = $this->errorsOf(fn () => (new EnvelopeRules())->parse(
            $this->body(['module' => 'Fees Module', 'task_type' => 'a-b', 'tenant_id' => '41; DROP']),
            'trace-abcdef12',
            self::PRODUCTS
        ));

        $this->assertEqualsCanonicalizing(['module', 'task_type', 'tenant_id'], array_keys($errors));
    }

    // ---- trace id ----------------------------------------------------------

    public function test_trace_id_is_taken_from_header_or_body_or_generated(): void
    {
        $this->assertSame('hdr-trace-001', TraceId::reconcile('hdr-trace-001', null));
        $this->assertSame('body-trace-001', TraceId::reconcile(null, 'body-trace-001'));
        $this->assertSame('same-trace-001', TraceId::reconcile('same-trace-001', 'same-trace-001'));
        $this->assertTrue(TraceId::isValid(TraceId::reconcile(null, null)));
    }

    public function test_a_bad_or_conflicting_trace_id_is_refused(): void
    {
        foreach ([['short', null], [null, 'has space in it'], ['a-valid-trace-1', 'a-valid-trace-2'], [str_repeat('x', 65), null]] as [$header, $body]) {
            try {
                TraceId::reconcile($header, $body);
                $this->fail('Should have been refused.');
            } catch (GatewayException $e) {
                $this->assertSame('invalid_request', $e->errorCode);
            }
        }

        $this->expectException(GatewayException::class);
        TraceId::reconcile(null, 12345);
    }

    // ---- tenant resolution -------------------------------------------------

    public function test_a_tenant_the_token_lists_is_accepted(): void
    {
        $this->assertSame(42, (new TenantResolver())->resolve($this->principal([41, 42]), '42'));
    }

    public function test_a_tenant_outside_the_token_is_refused_not_widened(): void
    {
        try {
            (new TenantResolver())->resolve($this->principal([41, 42]), '99');
            $this->fail('Should have been refused.');
        } catch (GatewayException $e) {
            $this->assertSame('tenant_mismatch', $e->errorCode);
            $this->assertSame(403, $e->status);
        }
    }

    public function test_a_single_tenant_token_needs_no_tenant_in_the_request(): void
    {
        $this->assertSame(41, (new TenantResolver())->resolve($this->principal([41]), null));
    }

    public function test_a_multi_tenant_token_must_say_which_tenant(): void
    {
        $this->expectException(GatewayException::class);

        (new TenantResolver())->resolve($this->principal([41, 42]), null);
    }

    public function test_only_a_super_admin_user_may_select_a_tenant_outside_their_list(): void
    {
        $this->assertSame(99, (new TenantResolver())->resolve($this->principal([41], true, Principal::USER), '99'));

        $this->expectException(GatewayException::class);
        (new TenantResolver())->resolve($this->principal([41], false, Principal::USER), '99');
    }

    public function test_tenant_values_that_are_not_institute_ids_never_match(): void
    {
        foreach (['0', '-1', '41.0', '041', ' 41', '41 ', '4e1', '41,42', "41\n", '99999999999999999999'] as $odd) {
            try {
                (new TenantResolver())->resolve($this->principal([41, 41041, 99], true), $odd);
                $this->fail("Tenant '{$odd}' should have been refused.");
            } catch (GatewayException $e) {
                $this->assertSame('tenant_mismatch', $e->errorCode);
            }
        }
    }
}
