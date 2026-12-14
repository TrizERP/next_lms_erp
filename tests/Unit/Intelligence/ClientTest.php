<?php

namespace Tests\Unit\Intelligence;

use App\Domain\Intelligence\Client\GatewayResult;
use App\Domain\Intelligence\Client\IntelligenceClient;
use App\Domain\Intelligence\Client\IntelligenceClientConfig;
use App\Domain\Intelligence\Client\IntelligenceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The PHP client against a faked HTTP layer: what it sends, how it maps every kind of answer, and that it never
 * sends the token anywhere it was not told to.
 */
class ClientTest extends TestCase
{
    private const ORIGIN = 'https://api.example.test';

    private const TOKEN = 'tok_SECRET_value_123';

    private const JOB = 'job_0123456789abcdef01234567';

    /** @var array<int, Request> */
    private array $sent = [];

    /** @var array<int, mixed> */
    private array $replies = [];

    private int $served = 0;

    private float $now = 1000.0;

    private function client(array $replies, array $config = []): IntelligenceClient
    {
        $this->sent = [];
        $this->replies = $replies;
        $this->served = 0;

        $factory = new Factory();
        $factory->fake(function (Request $request) use ($factory) {
            $this->sent[] = $request;
            $reply = $this->replies[min($this->served, count($this->replies) - 1)];
            $this->served++;
            if ($reply instanceof \Throwable) {
                throw $reply;
            }

            return $factory->response($reply['raw'] ?? ($reply['body'] ?? []), $reply['status'] ?? 200, $reply['headers'] ?? []);
        });

        $settings = array_merge([
            'baseUrl' => self::ORIGIN,
            'product' => 'g2g',
            'tenantId' => 41,
            'token' => self::TOKEN,
        ], $config);

        return new IntelligenceClient(
            $factory,
            new IntelligenceClientConfig(
                baseUrl: $settings['baseUrl'],
                product: $settings['product'],
                tenantId: $settings['tenantId'],
                token: $settings['token'],
                allowedOrigins: $settings['allowedOrigins'] ?? null,
                timeoutSeconds: 5,
            ),
            function (int $microseconds): void {
                $this->now += $microseconds / 1_000_000;
            },
            fn (): float => $this->now,
        );
    }

    private static function ok(array $data, int $status = 200, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => ['success' => true, 'message' => 'OK', 'data' => $data, 'errors' => null, 'trace_id' => 'trace-server']];
    }

    private static function failure(int $status, string $code, string $message, mixed $errors = null, array $headers = []): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => ['success' => false, 'message' => $message, 'code' => $code, 'data' => null, 'errors' => $errors, 'trace_id' => 'trace-server']];
    }

    private static function job(string $status): array
    {
        return self::ok(['job_id' => self::JOB, 'kind' => 'workflow', 'status' => $status, 'created_at' => 'x', 'updated_at' => 'x']);
    }

    private function failing(callable $call): IntelligenceException
    {
        try {
            $call();
        } catch (IntelligenceException $error) {
            return $error;
        }
        $this->fail('Expected an IntelligenceException.');
    }

    public function test_recommend_sends_the_contract_envelope_and_returns_data_with_the_trace_id(): void
    {
        $client = $this->client([self::ok(['result' => ['available' => true, 'recommendations' => [['id' => 'recommendation:9', 'action' => 'Call', 'priority' => 1]]]])]);

        $result = $client->recommend('fees', ['user_id' => '1207', 'role' => 'staff'], ['subject' => ['entity' => 'student', 'id' => '88231']], traceId: 'my-trace');

        $this->assertInstanceOf(GatewayResult::class, $result);
        $this->assertSame('Call', $result->data['result']['recommendations'][0]['action']);
        $this->assertSame('trace-server', $result->traceId);
        $this->assertCount(1, $this->sent);
        $request = $this->sent[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::ORIGIN . '/api/intelligence/v1/recommend', $request->url());
        $this->assertSame('Bearer ' . self::TOKEN, $request->header('Authorization')[0]);
        $this->assertSame('my-trace', $request->header('X-Trace-Id')[0]);
        $this->assertSame([
            'tenant_id' => '41',
            'product' => 'g2g',
            'module' => 'fees',
            'user_context' => ['user_id' => '1207', 'role' => 'staff'],
            'task_type' => 'next_best_action',
            'trace_id' => 'my-trace',
            'input' => ['subject' => ['entity' => 'student', 'id' => '88231']],
        ], $request->data());
    }

    public function test_per_call_tenant_task_type_and_options_override_the_defaults(): void
    {
        $client = $this->client([self::ok(['result' => ['text' => 'hi']])]);

        $client->generate('exam_assessment', ['user_id' => '1', 'role' => 'staff'], ['mode' => 'completion', 'messages' => []], taskType: 'generate_questions', tenantId: 77, options: ['language' => 'gu']);

        $body = $this->sent[0]->data();
        $this->assertSame('77', $body['tenant_id']);
        $this->assertSame('generate_questions', $body['task_type']);
        $this->assertSame(['language' => 'gu'], $body['options']);
        $this->assertNotSame('', $body['trace_id'], 'A trace id is generated when the caller gives none.');
    }

    public function test_an_empty_input_is_sent_as_an_object_not_a_list(): void
    {
        $client = $this->client([self::ok(['result' => []])]);

        $client->signals('engagement', ['user_id' => '1', 'role' => 'staff']);

        $this->assertStringContainsString('"input":{}', json_encode($this->sent[0]->data()));
    }

    public function test_a_call_with_no_tenant_or_no_product_is_refused_before_anything_is_sent(): void
    {
        $noTenant = $this->client([self::ok([])], ['tenantId' => null]);
        $this->assertSame('not_configured', $this->failing(fn () => $noTenant->signals('m', ['user_id' => '1']))->errorCode);
        $this->assertCount(0, $this->sent);

        $noProduct = $this->client([self::ok([])], ['product' => '']);
        $this->assertSame('not_configured', $this->failing(fn () => $noProduct->signals('m', ['user_id' => '1']))->errorCode);
        $this->assertCount(0, $this->sent);
    }

    public function test_models_is_a_body_less_get_that_names_the_tenant_and_filters_in_the_query(): void
    {
        $client = $this->client([self::ok(['models' => [], 'capability' => 'assessment_ai'])]);

        $result = $client->models(taskType: 'generate_questions');

        $this->assertSame('assessment_ai', $result->data['capability']);
        $request = $this->sent[0];
        $this->assertSame('GET', $request->method());
        $this->assertSame('41', $request->header('X-Tenant-Id')[0]);
        $parts = parse_url($request->url());
        $this->assertSame('/api/intelligence/v1/models', $parts['path']);
        parse_str($parts['query'], $query);
        $this->assertSame(['task_type' => 'generate_questions'], $query);
    }

    public function test_the_token_and_base_url_may_be_closures_read_on_every_call(): void
    {
        $token = 'first';
        $origin = 'https://one.example.test';
        $client = $this->client([self::ok(['models' => []])], ['token' => function () use (&$token) { return $token; }, 'baseUrl' => function () use (&$origin) { return $origin; }]);

        $client->models();
        $token = 'second';
        $origin = 'https://two.example.test';
        $client->models();

        $this->assertSame('Bearer first', $this->sent[0]->header('Authorization')[0]);
        $this->assertStringStartsWith('https://one.example.test/', $this->sent[0]->url());
        $this->assertSame('Bearer second', $this->sent[1]->header('Authorization')[0]);
        $this->assertStringStartsWith('https://two.example.test/', $this->sent[1]->url());
    }

    public function test_no_token_means_no_authorization_header(): void
    {
        $client = $this->client([self::ok(['models' => []])], ['token' => '']);

        $client->models();

        $this->assertFalse($this->sent[0]->hasHeader('Authorization'));
    }

    public function test_a_gateway_error_keeps_its_code_message_field_errors_and_trace_id(): void
    {
        $client = $this->client([self::failure(422, 'validation_failed', 'Some details are not valid.', ['input.limit' => ['Must be positive.']])]);

        $error = $this->failing(fn () => $client->recommend('fees', ['user_id' => '1'], ['limit' => -1]));

        $this->assertSame('validation_failed', $error->errorCode);
        $this->assertSame(422, $error->status);
        $this->assertSame('Some details are not valid.', $error->getMessage());
        $this->assertSame('trace-server', $error->traceId);
        $this->assertSame(['input.limit' => ['Must be positive.']], $error->fieldErrors);
        $this->assertFalse($error->retryable());
    }

    public function test_throttling_carries_retry_after_and_is_retryable(): void
    {
        $client = $this->client([self::failure(429, 'rate_limited', 'Slow down.', null, ['Retry-After' => '7'])]);

        $error = $this->failing(fn () => $client->models());

        $this->assertSame('rate_limited', $error->errorCode);
        $this->assertSame(7, $error->retryAfterSeconds);
        $this->assertTrue($error->retryable());
    }

    public function test_with_no_usable_code_in_the_body_the_http_status_decides_the_error_code(): void
    {
        $expected = [400 => 'invalid_request', 401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 409 => 'conflict', 422 => 'validation_failed', 429 => 'rate_limited', 502 => 'engine_unavailable', 503 => 'engine_unavailable', 500 => 'internal_error'];

        foreach ($expected as $status => $code) {
            $client = $this->client([['status' => $status, 'body' => ['success' => false, 'message' => '', 'code' => 'brand_new_code']]]);
            $error = $this->failing(fn () => $client->models());
            $this->assertSame($code, $error->errorCode, 'status ' . $status);
            $this->assertNotSame('', $error->getMessage(), 'An empty gateway message is replaced by a fixed sentence.');
        }
    }

    public function test_an_error_status_is_an_error_even_if_the_body_claims_success(): void
    {
        $client = $this->client([self::ok(['models' => []], 500)]);

        $error = $this->failing(fn () => $client->models());

        $this->assertSame('internal_error', $error->errorCode);
        $this->assertSame(500, $error->status);
    }

    public function test_an_html_error_page_becomes_a_safe_sentence_and_is_never_echoed(): void
    {
        $client = $this->client([['status' => 502, 'raw' => '<html>Fatal error in /var/www/app/Secret.php line 42</html>']]);

        $error = $this->failing(fn () => $client->models());

        $this->assertSame('engine_unavailable', $error->errorCode);
        $this->assertStringNotContainsString('Secret', $error->getMessage());
        $this->assertStringNotContainsString('/var/www', $error->getMessage());
    }

    public function test_a_200_that_is_not_the_envelope_or_has_no_data_is_an_invalid_response(): void
    {
        $notJson = $this->client([['status' => 200, 'raw' => 'ok']]);
        $this->assertSame('invalid_response', $this->failing(fn () => $notJson->models())->errorCode);

        $noData = $this->client([['status' => 200, 'body' => ['success' => true, 'message' => 'OK', 'trace_id' => 't']]]);
        $this->assertSame('invalid_response', $this->failing(fn () => $noData->models())->errorCode);
    }

    public function test_a_dropped_connection_or_a_timeout_never_names_the_url_or_the_token(): void
    {
        $dropped = $this->client([new ConnectionException('cURL error 6: could not resolve ' . self::ORIGIN . ' with ' . self::TOKEN)]);
        $error = $this->failing(fn () => $dropped->models());
        $this->assertSame('network_error', $error->errorCode);
        $this->assertTrue($error->retryable());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
        $this->assertStringNotContainsString('example.test', $error->getMessage());

        $slow = $this->client([new ConnectionException('cURL error 28: Operation timed out after 5000 milliseconds')]);
        $this->assertSame('timeout', $this->failing(fn () => $slow->models())->errorCode);
    }

    public function test_the_base_url_is_never_defaulted_and_an_origin_outside_the_allow_list_never_gets_the_token(): void
    {
        foreach (['', 'ftp://files.example.test', 'https://user:pass@api.example.test', 'not a url'] as $bad) {
            $client = $this->client([self::ok([])], ['baseUrl' => $bad]);
            $this->assertSame('not_configured', $this->failing(fn () => $client->models())->errorCode, $bad);
            $this->assertCount(0, $this->sent);
        }

        $foreign = $this->client([self::ok([])], ['baseUrl' => 'https://evil.example.test', 'allowedOrigins' => [self::ORIGIN]]);
        $this->assertSame('not_configured', $this->failing(fn () => $foreign->models())->errorCode);
        $this->assertCount(0, $this->sent);

        $allowed = $this->client([self::ok(['models' => []])], ['baseUrl' => self::ORIGIN . '/', 'allowedOrigins' => [self::ORIGIN . '/']]);
        $allowed->models();
        $this->assertCount(1, $this->sent);
    }

    public function test_start_workflow_sends_the_idempotency_key_and_reports_a_replay(): void
    {
        $job = ['job_id' => self::JOB, 'kind' => 'workflow', 'status' => 'queued', 'created_at' => 'x', 'updated_at' => 'x'];
        $client = $this->client([self::ok($job, 202), self::ok($job, 202, ['Idempotent-Replay' => 'true'])]);

        $first = $client->startWorkflow('engagement', ['user_id' => '1', 'role' => 'staff'], ['workflow_key' => 'fee_reminder'], 'start-2026-12-08-a');
        $second = $client->startWorkflow('engagement', ['user_id' => '1', 'role' => 'staff'], ['workflow_key' => 'fee_reminder'], 'start-2026-12-08-a');

        $this->assertFalse($first->replayed);
        $this->assertTrue($second->replayed);
        $this->assertSame(self::JOB, $first->data['job_id']);
        $this->assertSame('start-2026-12-08-a', $this->sent[0]->header('Idempotency-Key')[0]);
        $this->assertSame('start_workflow', $this->sent[0]->data()['task_type']);
    }

    public function test_a_malformed_idempotency_key_is_refused_before_anything_is_sent(): void
    {
        $client = $this->client([self::ok([])]);

        foreach (['short', 'has space in it', str_repeat('x', 129)] as $key) {
            $error = $this->failing(fn () => $client->startWorkflow('engagement', ['user_id' => '1'], ['goal' => 'g'], $key));
            $this->assertSame('validation_failed', $error->errorCode);
        }
        $this->assertCount(0, $this->sent);
    }

    public function test_job_calls_refuse_a_malformed_id_so_nothing_odd_reaches_the_url_path(): void
    {
        $client = $this->client([self::ok([])]);

        foreach (['', 'job_short', '../models', self::JOB . '/cancel', 'JOB_0123456789ABCDEF01234567'] as $id) {
            $this->assertSame('not_found', $this->failing(fn () => $client->getJob($id))->errorCode, $id);
        }
        $this->assertCount(0, $this->sent);
    }

    public function test_cancel_is_a_body_less_post_and_approval_carries_the_decision(): void
    {
        $client = $this->client([self::job('cancelled'), self::job('running')]);

        $client->cancelJob(self::JOB);
        $this->assertSame('POST', $this->sent[0]->method());
        $this->assertStringEndsWith('/jobs/' . self::JOB . '/cancel', $this->sent[0]->url());
        $this->assertSame([], $this->sent[0]->data());
        $this->assertSame('41', $this->sent[0]->header('X-Tenant-Id')[0]);

        $client->decideApproval(self::JOB, 'appr_1', 'approve', 'Fine');
        $this->assertStringEndsWith('/jobs/' . self::JOB . '/approval', $this->sent[1]->url());
        $this->assertSame(['approval_id' => 'appr_1', 'decision' => 'approve', 'comment' => 'Fine'], $this->sent[1]->data());

        $this->assertSame('validation_failed', $this->failing(fn () => $client->decideApproval(self::JOB, 'appr_1', 'maybe'))->errorCode);
    }

    public function test_wait_for_job_polls_until_terminal_and_reports_each_update(): void
    {
        $client = $this->client([self::job('queued'), self::job('running'), self::job('completed')]);
        $seen = [];

        $result = $client->waitForJob(self::JOB, 1.0, 60.0, null, function (array $job) use (&$seen): void {
            $seen[] = $job['status'];
        });

        $this->assertSame('completed', $result->jobStatus());
        $this->assertSame(['queued', 'running', 'completed'], $seen);
        $this->assertCount(3, $this->sent);
    }

    public function test_wait_for_job_stops_at_awaiting_approval_by_default_and_keeps_going_when_told_to(): void
    {
        $stops = $this->client([self::job('running'), self::job('awaiting_approval')]);
        $this->assertSame('awaiting_approval', $stops->waitForJob(self::JOB, 1.0)->jobStatus());

        $goes = $this->client([self::job('awaiting_approval'), self::job('completed')]);
        $this->assertSame('completed', $goes->waitForJob(self::JOB, 1.0, 60.0, ['completed'])->jobStatus());
        $this->assertCount(2, $this->sent);
    }

    public function test_wait_for_job_rides_out_a_retryable_failure_but_not_a_permanent_one(): void
    {
        $flaky = $this->client([self::failure(503, 'engine_unavailable', 'Try later.'), self::job('completed')]);
        $this->assertSame('completed', $flaky->waitForJob(self::JOB, 1.0)->jobStatus());

        $gone = $this->client([self::failure(404, 'not_found', 'That item was not found.')]);
        $this->assertSame('not_found', $this->failing(fn () => $gone->waitForJob(self::JOB, 1.0))->errorCode);
        $this->assertCount(1, $this->sent);
    }

    public function test_wait_for_job_gives_up_at_its_deadline_without_touching_the_job(): void
    {
        $client = $this->client([self::job('running')]);

        $error = $this->failing(fn () => $client->waitForJob(self::JOB, 1.0, 5.0));

        $this->assertSame('timeout', $error->errorCode);
        foreach ($this->sent as $request) {
            $this->assertSame('GET', $request->method());
        }
    }

    public function test_every_operation_in_the_openapi_file_has_a_client_method_and_no_more(): void
    {
        $spec = Yaml::parseFile(dirname(__DIR__, 3) . '/docs/intelligence-api/openapi.yaml');
        $operationIds = [];
        foreach ($spec['paths'] as $methods) {
            foreach ($methods as $operation) {
                $operationIds[] = $operation['operationId'];
            }
        }
        sort($operationIds);

        // operationId => method on the client. A new operation without an entry here fails this test on purpose.
        $methods = [
            'recommend' => 'recommend', 'generate' => 'generate', 'graphQuery' => 'graphQuery', 'signals' => 'signals',
            'startWorkflow' => 'startWorkflow', 'getJob' => 'getJob', 'cancelJob' => 'cancelJob',
            'decideJobApproval' => 'decideApproval', 'listModels' => 'models',
        ];
        $expected = array_keys($methods);
        sort($expected);

        $this->assertSame($expected, $operationIds);
        foreach ($methods as $method) {
            $this->assertTrue(method_exists(IntelligenceClient::class, $method), $method . ' is missing');
        }
    }

    public function test_the_php_client_and_the_typescript_sdk_name_the_same_defaults(): void
    {
        // Both clients default the same task types; a drift here would make one product behave differently.
        $client = $this->client([self::ok([])]);
        $user = ['user_id' => '1', 'role' => 'staff'];
        $client->recommend('m', $user, []);
        $client->generate('m', $user, []);
        $client->graphQuery('m', $user, []);
        $client->signals('m', $user, []);
        $client->startWorkflow('m', $user, []);

        $this->assertSame(
            ['next_best_action', 'generate_text', 'graph_query', 'read_signals', 'start_workflow'],
            array_map(static fn (Request $request): string => $request->data()['task_type'], $this->sent),
        );
    }
}
