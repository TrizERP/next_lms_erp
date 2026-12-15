<?php

namespace App\Services\Mcp;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Run a write at most once per idempotency key.
 *
 * The key is scoped to tool, user and institute, so one caller's key can neither replay nor block another's. The
 * first call runs and its result is kept; the same key again returns that result with `idempotent_replay: true`
 * and does not run the tool. The same key with a different request is refused, not replayed. While the first call
 * is still running, a second with the same key gets a 409 rather than racing it. A call that FAILS stores nothing,
 * so it can be tried again.
 *
 * Stored in the application cache with a TTL (config mcp.idempotency): no table, so nothing here touches the schema.
 */
class McpIdempotency
{
    private function store(): Repository
    {
        return Cache::store();
    }

    /**
     * @param  array<string, mixed>  $arguments  the request, used only to tell a replay from a reused key
     * @param  callable(): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    public function once(string $tool, McpRequestContext $context, string $key, array $arguments, callable $run): array
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 128 || ! preg_match('/^[A-Za-z0-9._:\-]+$/', $key)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['The idempotency key must be 1-128 characters of letters, digits, . _ : or -.'],
            ]);
        }

        $base = 'mcp:idem:'.hash('sha256', implode('|', [$tool, $context->selectedInstituteId, $context->userId, $key]));
        $fingerprint = hash('sha256', json_encode($this->canonical($arguments), JSON_THROW_ON_ERROR));
        $ttl = now()->addMinutes(max(1, (int) config('mcp.idempotency.ttl_minutes', 1440)));

        $done = $this->store()->get($base);
        if (is_array($done)) {
            return $this->replay($done, $fingerprint);
        }

        $lock = $this->store()->lock($base.':lock', max(5, (int) config('mcp.idempotency.lock_seconds', 120)));
        if (! $lock->get()) {
            throw new ConflictHttpException('A request with this idempotency key is already being processed.');
        }

        try {
            // Another worker may have finished between the first read and taking the lock.
            $done = $this->store()->get($base);
            if (is_array($done)) {
                return $this->replay($done, $fingerprint);
            }

            $result = $run();
            $this->store()->put($base, ['fingerprint' => $fingerprint, 'result' => $result], $ttl);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $done
     * @return array<string, mixed>
     */
    private function replay(array $done, string $fingerprint): array
    {
        if (! hash_equals((string) ($done['fingerprint'] ?? ''), $fingerprint)) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['This idempotency key was already used for a different request.'],
            ]);
        }

        return array_merge((array) $done['result'], ['idempotent_replay' => true]);
    }

    private function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map(fn ($v) => $this->canonical($v), $value);
            if (! array_is_list($value)) {
                ksort($value);
            }
        }

        return $value;
    }
}
