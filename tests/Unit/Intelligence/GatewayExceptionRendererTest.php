<?php

namespace Tests\Unit\Intelligence;

use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Gateway\GatewayExceptionRenderer;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Laravel's router turns an exception into a response before IntelligenceMeter can catch it, so a refusal raised by an endpoint (422, 403, ...) would
 * leave as a bare 500. This renderer is what gives it its status, code and trace id back; it must do that only for the gateway's own paths.
 */
class GatewayExceptionRendererTest extends TestCase
{
    private const PREFIX = 'api/intelligence/v1';

    private function request(string $path, ?string $traceId = null): Request
    {
        $request = Request::create('/' . $path, 'POST');
        if ($traceId !== null) {
            $request->attributes->set('intelligence.trace_id', $traceId);
        }

        return $request;
    }

    public function test_a_gateway_refusal_keeps_its_status_code_message_and_trace_id(): void
    {
        $response = GatewayExceptionRenderer::render(GatewayException::validationFailed(['input.limit' => ['bad']]), $this->request('api/intelligence/v1/signals', 'trace-1'), self::PREFIX);

        $this->assertSame(422, $response->getStatusCode());
        $body = $response->getData(true);
        $this->assertFalse($body['success']);
        $this->assertSame('validation_failed', $body['code']);
        $this->assertSame(['input.limit' => ['bad']], $body['errors']);
        $this->assertSame('trace-1', $body['trace_id']);
        $this->assertSame('trace-1', $response->headers->get('X-Trace-Id'));
    }

    public function test_a_rate_limit_keeps_its_retry_after_header(): void
    {
        $response = GatewayExceptionRenderer::render(GatewayException::rateLimited(12), $this->request('api/intelligence/v1/recommend', 't'), self::PREFIX);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('12', $response->headers->get('Retry-After'));
    }

    public function test_any_other_error_becomes_the_fixed_internal_answer_and_leaks_nothing(): void
    {
        $response = GatewayExceptionRenderer::render(new RuntimeException('SQLSTATE[42S02] table secrets'), $this->request('api/intelligence/v1/signals', 't'), self::PREFIX);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('internal_error', $response->getData(true)['code']);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public function test_a_trace_id_is_generated_when_the_call_never_got_one(): void
    {
        $response = GatewayExceptionRenderer::render(GatewayException::forbidden(), $this->request('api/intelligence/v1/signals'), self::PREFIX);

        $this->assertNotSame('', $response->getData(true)['trace_id']);
    }

    public function test_http_exceptions_keep_the_frameworks_own_answer(): void
    {
        $this->assertNull(GatewayExceptionRenderer::render(new NotFoundHttpException(), $this->request('api/intelligence/v1/nope'), self::PREFIX));
    }

    public function test_requests_outside_the_gateway_prefix_are_left_alone(): void
    {
        foreach (['api/ai/ask', 'api/intelligence/v10/signals', 'api/intelligence'] as $path) {
            $this->assertNull(GatewayExceptionRenderer::render(GatewayException::forbidden(), $this->request($path), self::PREFIX), $path);
        }
        $this->assertNull(GatewayExceptionRenderer::render(GatewayException::forbidden(), $this->request('api/intelligence/v1/signals'), ''));
    }
}
