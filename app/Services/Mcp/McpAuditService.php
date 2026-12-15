<?php

namespace App\Services\Mcp;

use Illuminate\Support\Facades\DB;
use Throwable;

class McpAuditService
{
    public function log(array $payload): void
    {
        if (! config('mcp.audit.enabled', true)) {
            return;
        }

        try {
            DB::table('mcp_audit_logs')->insert([
                'request_id' => $payload['request_id'] ?? null,
                'endpoint' => $payload['endpoint'] ?? null,
                'tool_name' => $payload['tool_name'] ?? null,
                'user_id' => $payload['user_id'] ?? null,
                'sub_institute_id' => $payload['sub_institute_id'] ?? null,
                'status_code' => $payload['status_code'] ?? null,
                'outcome' => $payload['outcome'] ?? null,
                'input_payload' => isset($payload['input_payload']) ? json_encode($this->sanitize($payload['input_payload'])) : null,
                'response_payload' => isset($payload['response_payload']) ? json_encode($this->sanitize($payload['response_payload'])) : null,
                'error_code' => $payload['error_code'] ?? null,
                'error_message' => $payload['error_message'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // Audit logging must never break business execution.
        }
    }

    /**
     * A request turned away before it reached a tool: no valid token (401) or over a rate limit (429).
     *
     * Only what is needed to investigate it: the route, the status, the reason, the caller's address and, when the token was good enough
     * to name one, the user and school. Never the token, the headers or the body, which can hold credentials and personal data.
     */
    public function logRejection(\Illuminate\Http\Request $request, int $status, string $reason, ?array $auth = null): void
    {
        $auth ??= (array) $request->attributes->get('mcp_auth', []);

        $this->log([
            'endpoint' => substr('/' . ltrim($request->path(), '/'), 0, 190),
            'tool_name' => null,
            'user_id' => isset($auth['user_id']) ? (int) $auth['user_id'] : null,
            'sub_institute_id' => isset($auth['sub_institute_id']) && $auth['sub_institute_id'] !== '' ? (int) $auth['sub_institute_id'] : null,
            'status_code' => $status,
            'outcome' => $status === 429 ? 'rate_limited' : 'unauthenticated',
            'input_payload' => ['reason' => $reason, 'ip' => $request->ip(), 'method' => $request->method()],
            'error_code' => (string) $status,
            'error_message' => $reason,
        ]);
    }

    /**
     * A tool call made inside the server by an agent pipeline. It never passes the HTTP transports, which write the audit row for
     * outside callers, so without this a pipeline's reads of student, fee and staff data left no `mcp_audit_logs` row at all.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function logInProcess(string $tool, array $arguments, \App\Services\Mcp\McpRequestContext $context, string $caller, ?\Throwable $error = null): void
    {
        $this->log([
            'endpoint' => 'in-process:' . $caller,
            'tool_name' => $tool,
            'user_id' => $context->userId,
            'sub_institute_id' => $context->selectedInstituteId,
            'status_code' => $error === null ? 200 : 500,
            'outcome' => $error === null ? 'success' : 'error',
            'input_payload' => ['arguments' => $arguments, 'client' => $caller],
            'error_message' => $error?->getMessage(),
        ]);
    }

    private function sanitize(mixed $value): mixed
    {
        $sensitiveKeys = ['password', 'token', 'access_token', 'refresh_token', 'pan_card', 'aadhar', 'adharnumber', 'secret', 'api_key', 'apikey', 'otp', 'authorization', 'client_secret', 'private_key', 'password_confirmation'];

        if (is_array($value)) {
            $sanitized = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array(strtolower($key), $sensitiveKeys, true)) {
                    $sanitized[$key] = '[REDACTED]';
                    continue;
                }

                $sanitized[$key] = $this->sanitize($item);
            }

            return $sanitized;
        }

        if (is_string($value) && strlen($value) > 4000) {
            return substr($value, 0, 4000) . '...';
        }

        return $value;
    }
}
