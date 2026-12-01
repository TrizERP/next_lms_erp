<?php

namespace Tests\Support;

use App\Domain\AI\Configuration\AiModelClientFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

/**
 * TEST ONLY (Phase 6 load testing). One "model call" made through the REAL provider chain (the real resolver, the real DeepSeek and Gemini
 * clients, the real fallback chain and the real provider governor) with the provider's HTTP answer faked:
 *
 *   - latency: `load_cfg` gives each provider a base latency; every call takes base x (0.5 .. 1.5), the factor derived from the call's own
 *     id so a run is reproducible. (The latencies are a mocked MODEL of a provider, scaled far below real model latency so a test takes
 *     minutes, not hours: results are relative, never real-time claims.)
 *   - behaviour: `load_provider` says ok / status N / connection failure per provider, optionally only until `fail_until` (an outage that
 *     ends), and can be changed while workers run.
 * Every faked HTTP request is a row in `load_calls` (provider, status, when), so the test can measure what each provider really saw.
 */
trait MakesLoadCalls
{
    protected function loadCall(string $tag, int $index, int $tenant): ?string
    {
        // A long-lived worker keeps its HTTP factory and fakes pile up on it: every call starts from a clean one.
        app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Facade::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);

        $answer = function (string $provider) use ($tag, $index) {
            $cfg = DB::table('load_cfg')->where('provider', $provider)->first();
            $base = (float) ($cfg->base ?? 0.5);
            $factor = 0.5 + (crc32($tag . '|' . $index . '|' . $provider) % 1000) / 1000;
            $started = microtime(true);
            $row = DB::table('load_provider')->where('provider', $provider)->first();
            $failing = $row && $row->mode !== 'ok' && ((float) $row->fail_until <= 0 || microtime(true) < (float) $row->fail_until);

            // A failing provider answers fast (a refusal is not a generation); a healthy one takes its generation time.
            usleep((int) (($failing ? 0.05 : $base * $factor) * 1_000_000));
            $log = fn (int $status, string $note = '') => DB::table('load_calls')->insert(['provider' => $provider, 'job_tag' => $tag, 'call_index' => $index, 'status' => $status, 'pid' => getmypid(), 'started_at' => $started, 'finished_at' => microtime(true), 'note' => $note]);

            if ($failing && $row->mode === 'conn') {
                $log(0, 'connection failed');
                throw new ConnectionException('cURL error 7: Failed to connect to ' . $provider);
            }

            if ($failing) {
                $log((int) $row->status);

                return Http::response('{"error":{"message":"scripted ' . (int) $row->status . '"}}', (int) $row->status, $row->retry_after ? ['Retry-After' => (string) (int) $row->retry_after] : []);
            }

            $log(200);

            return $provider === 'deepseek'
                ? Http::response(['choices' => [['message' => ['content' => 'ANSWER']]]], 200)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ANSWER']]], 'finishReason' => 'STOP']]], 200);
        };

        Http::fake([
            'api.deepseek.com/*' => fn () => $answer('deepseek'),
            'generativelanguage.googleapis.com/*' => fn () => $answer('gemini'),
        ]);
        Http::preventStrayRequests();

        return app(AiModelClientFactory::class)->for('content_generation', $tenant)->chat([['role' => 'user', 'content' => 'x']], null, 100, null, false, 30);
    }
}
