<?php

namespace App\Domain\Intelligence\Client;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Throwable;

/**
 * Typed way for a Laravel product backend (hp_erp, K-12) to reach the Intelligence API.
 *
 * Give it the module, the user and the input; it builds the contract's envelope, sends it with the bearer token and
 * a trace id, and returns the contract's `data` or throws one IntelligenceException. Nothing at the call site builds
 * a URL, a header or an envelope.
 *
 * This folder depends only on Laravel's HTTP client and has no other reference to the host app, so it can be copied
 * to another Laravel backend by changing the namespace.
 */
final class IntelligenceClient
{
    private const JOB_ID = '/^job_[a-f0-9]{24}$/';

    private const IDEMPOTENCY_KEY = '/^[A-Za-z0-9._:-]{8,128}$/';

    private const TERMINAL = ['completed', 'failed', 'cancelled'];

    private const KNOWN_CODES = [
        'invalid_request', 'unauthenticated', 'forbidden', 'tenant_mismatch', 'product_mismatch', 'not_found', 'conflict',
        'validation_failed', 'rate_limited', 'quota_exceeded', 'engine_unavailable', 'provider_unavailable', 'internal_error',
    ];

    private const FIXED_MESSAGES = [
        'invalid_request' => 'The request was not understood.',
        'unauthenticated' => 'You are not signed in to the intelligence service.',
        'forbidden' => 'You do not have access to this.',
        'tenant_mismatch' => 'This request is not allowed for the selected school.',
        'product_mismatch' => 'This request is not allowed for this product.',
        'not_found' => 'That item was not found.',
        'conflict' => 'This conflicts with an earlier request.',
        'validation_failed' => 'Some details are not valid.',
        'rate_limited' => 'Too many requests. Try again shortly.',
        'quota_exceeded' => 'The usage limit for this service has been reached.',
        'engine_unavailable' => 'The intelligence service is unavailable. Try again shortly.',
        'provider_unavailable' => 'The AI provider is unavailable. Try again shortly.',
        'internal_error' => 'Something went wrong. Try again shortly.',
        IntelligenceException::NETWORK_ERROR => 'Could not reach the intelligence service.',
        IntelligenceException::TIMEOUT => 'The intelligence service took too long to answer.',
        IntelligenceException::INVALID_RESPONSE => 'The intelligence service sent an answer this app could not read.',
        IntelligenceException::NOT_CONFIGURED => 'The intelligence service is not configured.',
    ];

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  (Closure(int): void)|null  $sleep  Receives microseconds. Replaceable so waitForJob can be tested without waiting.
     * @param  (Closure(): float)|null  $clock  Seconds as a float. Replaceable for the same reason.
     */
    public function __construct(
        private readonly HttpFactory $http,
        private readonly IntelligenceClientConfig $config,
        ?Closure $sleep = null,
        ?Closure $clock = null,
    ) {
        $this->sleep = $sleep ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * @param  array<string, mixed>  $user  user_context: user_id, role, locale?, academic_year?, term_id?
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $options
     */
    public function recommend(string $module, array $user, array $input, ?string $taskType = null, string|int|null $tenantId = null, ?array $options = null, ?string $traceId = null): GatewayResult
    {
        return $this->enveloped('/recommend', $taskType ?? 'next_best_action', $module, $user, $input, $tenantId, $options, $traceId);
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $input  `mode` is `template` or `completion`.
     * @param  array<string, mixed>|null  $options
     */
    public function generate(string $module, array $user, array $input, ?string $taskType = null, string|int|null $tenantId = null, ?array $options = null, ?string $traceId = null): GatewayResult
    {
        return $this->enveloped('/generate', $taskType ?? 'generate_text', $module, $user, $input, $tenantId, $options, $traceId);
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $options
     */
    public function graphQuery(string $module, array $user, array $input, ?string $taskType = null, string|int|null $tenantId = null, ?array $options = null, ?string $traceId = null): GatewayResult
    {
        return $this->enveloped('/graph/query', $taskType ?? 'graph_query', $module, $user, $input, $tenantId, $options, $traceId);
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $options
     */
    public function signals(string $module, array $user, array $input = [], ?string $taskType = null, string|int|null $tenantId = null, ?array $options = null, ?string $traceId = null): GatewayResult
    {
        return $this->enveloped('/signals', $taskType ?? 'read_signals', $module, $user, $input, $tenantId, $options, $traceId);
    }

    /**
     * Start a named workflow or an orchestrated goal. Returns the job, not the outcome.
     *
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $input  `workflow_key` or `goal`.
     * @param  array<string, mixed>|null  $options
     *
     * @throws IntelligenceException
     */
    public function startWorkflow(string $module, array $user, array $input, ?string $idempotencyKey = null, ?string $taskType = null, string|int|null $tenantId = null, ?array $options = null, ?string $traceId = null): GatewayResult
    {
        if ($idempotencyKey !== null && preg_match(self::IDEMPOTENCY_KEY, $idempotencyKey) !== 1) {
            throw new IntelligenceException('validation_failed', 'The idempotency key must be 8 to 128 letters, digits, dots, dashes, underscores or colons.', 422);
        }

        return $this->enveloped('/workflows', $taskType ?? 'start_workflow', $module, $user, $input, $tenantId, $options, $traceId, $idempotencyKey);
    }

    /** Models available to a task, and the recommended choice. */
    public function models(?string $capability = null, ?string $taskType = null, string|int|null $tenantId = null, ?string $traceId = null): GatewayResult
    {
        return $this->send('GET', '/models', null, ['capability' => $capability, 'task_type' => $taskType], $this->tenantFor($tenantId), $traceId ?? $this->newTraceId());
    }

    public function getJob(string $jobId, string|int|null $tenantId = null, ?string $traceId = null): GatewayResult
    {
        return $this->send('GET', '/jobs/' . $this->jobId($jobId), null, [], $this->tenantFor($tenantId), $traceId ?? $this->newTraceId());
    }

    /** Only work that has not started can be cancelled; anything else is a `conflict`. */
    public function cancelJob(string $jobId, string|int|null $tenantId = null, ?string $traceId = null): GatewayResult
    {
        return $this->send('POST', '/jobs/' . $this->jobId($jobId) . '/cancel', null, [], $this->tenantFor($tenantId), $traceId ?? $this->newTraceId());
    }

    /** Approve or reject the approval a job is waiting on. User tokens only; a service token is refused. */
    public function decideApproval(string $jobId, string $approvalId, string $decision, ?string $comment = null, string|int|null $tenantId = null, ?string $traceId = null): GatewayResult
    {
        if (! in_array($decision, ['approve', 'reject'], true)) {
            throw new IntelligenceException('validation_failed', 'The decision must be approve or reject.', 422);
        }

        $body = ['approval_id' => $approvalId, 'decision' => $decision];
        if ($comment !== null) {
            $body['comment'] = $comment;
        }

        return $this->send('POST', '/jobs/' . $this->jobId($jobId) . '/approval', $body, [], $this->tenantFor($tenantId), $traceId ?? $this->newTraceId());
    }

    /**
     * Poll a job until it reaches one of `$until` (default: a terminal status, or awaiting_approval, because a job parked
     * on a person will not move by itself). A poll that fails with a retryable error is retried after a longer pause; any
     * other error, and the deadline, end the wait. Timing out does not touch the job.
     *
     * @param  array<int, string>|null  $until
     * @param  (Closure(array<string, mixed>): void)|null  $onUpdate
     *
     * @throws IntelligenceException
     */
    public function waitForJob(string $jobId, float $intervalSeconds = 2.0, float $timeoutSeconds = 300.0, ?array $until = null, ?Closure $onUpdate = null, string|int|null $tenantId = null): GatewayResult
    {
        $stops = $until ?? [...self::TERMINAL, 'awaiting_approval'];
        $deadline = ($this->clock)() + $timeoutSeconds;
        $pause = $intervalSeconds;
        $latest = null;

        while (true) {
            try {
                $latest = $this->getJob($jobId, $tenantId);
                $pause = $intervalSeconds;
                if ($onUpdate !== null) {
                    $onUpdate($latest->data);
                }
                $status = $latest->jobStatus();
                if ($status !== null && (in_array($status, $stops, true) || in_array($status, self::TERMINAL, true))) {
                    return $latest;
                }
            } catch (IntelligenceException $error) {
                if (! $error->retryable()) {
                    throw $error;
                }
                $pause = min($pause * 2, $intervalSeconds * 4);
            }

            if (($this->clock)() + $pause > $deadline) {
                throw new IntelligenceException(IntelligenceException::TIMEOUT, 'The job is still running. Check again later.', 0, $latest?->traceId);
            }
            ($this->sleep)((int) round($pause * 1_000_000));
        }
    }

    /**
     * @param  array<string, mixed>  $user
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $options
     */
    private function enveloped(string $path, string $defaultTask, string $module, array $user, array $input, string|int|null $tenantId, ?array $options, ?string $traceId, ?string $idempotencyKey = null): GatewayResult
    {
        if ($this->config->product === '') {
            throw $this->notConfigured();
        }

        $tenant = $this->tenantFor($tenantId);
        if ($tenant === '') {
            throw new IntelligenceException(IntelligenceException::NOT_CONFIGURED, 'No school is selected for this request.');
        }

        $traceId ??= $this->newTraceId();
        $body = [
            'tenant_id' => $tenant,
            'product' => $this->config->product,
            'module' => $module,
            'user_context' => $user,
            'task_type' => $defaultTask,
            'trace_id' => $traceId,
        ];
        if ($options !== null) {
            $body['options'] = $options;
        }
        // An empty PHP array would encode as [], and the contract's input is an object.
        $body['input'] = $input === [] ? new \stdClass() : $input;

        return $this->send('POST', $path, $body, [], '', $traceId, $idempotencyKey);
    }

    /**
     * The single HTTP path of this client.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string|null>  $query
     */
    private function send(string $method, string $path, ?array $body, array $query, string $tenantForHeader, string $traceId, ?string $idempotencyKey = null): GatewayResult
    {
        $base = $this->resolveBase();
        $token = $this->resolve($this->config->token);

        $headers = ['Accept' => 'application/json', 'X-Trace-Id' => $traceId];
        if ($tenantForHeader !== '') {
            $headers['X-Tenant-Id'] = $tenantForHeader;
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $request = $this->http
            ->withHeaders($headers)
            ->timeout($this->config->timeoutSeconds)
            ->connectTimeout($this->config->connectTimeoutSeconds)
            // A redirect would carry the bearer token to whatever host answers; the gateway never redirects.
            ->withoutRedirecting();
        if (is_string($token) && $token !== '') {
            $request = $request->withToken($token);
        }

        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        $filtered = array_filter($query, static fn (?string $value): bool => $value !== null && $value !== '');
        if ($filtered !== []) {
            $options['query'] = $filtered;
        }

        try {
            $response = $request->send($method, $base . $path, $options);
        } catch (ConnectionException $error) {
            // Not forwarding the message: it carries the URL.
            $timedOut = stripos($error->getMessage(), 'timed out') !== false || stripos($error->getMessage(), 'cURL error 28') !== false;
            $code = $timedOut ? IntelligenceException::TIMEOUT : IntelligenceException::NETWORK_ERROR;
            throw new IntelligenceException($code, self::FIXED_MESSAGES[$code], 0, $traceId);
        } catch (Throwable) {
            throw new IntelligenceException(IntelligenceException::NETWORK_ERROR, self::FIXED_MESSAGES[IntelligenceException::NETWORK_ERROR], 0, $traceId);
        }

        return $this->interpret($response, $traceId);
    }

    private function interpret(Response $response, string $sentTraceId): GatewayResult
    {
        $status = $response->status();
        $decoded = json_decode($response->body(), true);
        $isEnvelope = is_array($decoded) && array_key_exists('success', $decoded) && is_bool($decoded['success']);
        $traceId = ($isEnvelope && is_string($decoded['trace_id'] ?? null) && $decoded['trace_id'] !== '')
            ? $decoded['trace_id']
            : ($response->header('X-Trace-Id') !== '' ? $response->header('X-Trace-Id') : $sentTraceId);
        $retryAfter = $this->retryAfter($response);

        if (! $isEnvelope) {
            // An HTML error page, a proxy timeout, an empty body: say so without echoing it.
            $code = $response->successful() ? IntelligenceException::INVALID_RESPONSE : $this->codeFromStatus($status);
            throw new IntelligenceException($code, self::FIXED_MESSAGES[$code], $status, $traceId, null, $retryAfter);
        }

        if (! $response->successful() || $decoded['success'] !== true) {
            $sent = $decoded['code'] ?? null;
            $code = is_string($sent) && in_array($sent, self::KNOWN_CODES, true) ? $sent : $this->codeFromStatus($status);
            $message = is_string($decoded['message'] ?? null) && trim($decoded['message']) !== '' ? $decoded['message'] : self::FIXED_MESSAGES[$code];
            $errors = is_array($decoded['errors'] ?? null) ? $decoded['errors'] : null;
            throw new IntelligenceException($code, $message, $status, $traceId, $errors, $retryAfter);
        }

        $data = $decoded['data'] ?? null;
        if (! is_array($data)) {
            throw new IntelligenceException(IntelligenceException::INVALID_RESPONSE, self::FIXED_MESSAGES[IntelligenceException::INVALID_RESPONSE], $status, $traceId);
        }

        return new GatewayResult(
            $data,
            is_string($decoded['message'] ?? null) ? $decoded['message'] : '',
            $traceId,
            strtolower($response->header('Idempotent-Replay')) === 'true',
        );
    }

    private function resolveBase(): string
    {
        $raw = trim((string) $this->resolve($this->config->baseUrl));
        $parts = $raw === '' ? false : parse_url($raw);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw $this->notConfigured();
        }

        $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if ($this->config->allowedOrigins !== null) {
            $allowed = array_map(static fn (string $item): string => strtolower(rtrim($item, '/')), $this->config->allowedOrigins);
            if (! in_array($origin, $allowed, true)) {
                throw $this->notConfigured();
            }
        }

        return $origin . '/' . trim($this->config->apiPath, '/');
    }

    private function notConfigured(): IntelligenceException
    {
        return new IntelligenceException(IntelligenceException::NOT_CONFIGURED, self::FIXED_MESSAGES[IntelligenceException::NOT_CONFIGURED]);
    }

    private function tenantFor(string|int|null $explicit): string
    {
        $value = $explicit ?? $this->resolve($this->config->tenantId);

        return $value === null ? '' : trim((string) $value);
    }

    private function jobId(string $jobId): string
    {
        if (preg_match(self::JOB_ID, $jobId) !== 1) {
            throw new IntelligenceException('not_found', self::FIXED_MESSAGES['not_found'], 404);
        }

        return $jobId;
    }

    private function newTraceId(): string
    {
        return (string) Str::uuid();
    }

    private function resolve(mixed $value): mixed
    {
        return $value instanceof Closure ? $value() : $value;
    }

    private function retryAfter(Response $response): ?int
    {
        $raw = $response->header('Retry-After');

        return $raw !== '' && is_numeric($raw) && (float) $raw >= 0 ? (int) ceil((float) $raw) : null;
    }

    private function codeFromStatus(int $status): string
    {
        return match ($status) {
            400 => 'invalid_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            422 => 'validation_failed',
            429 => 'rate_limited',
            502, 503, 504 => 'engine_unavailable',
            default => 'internal_error',
        };
    }
}
