<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

/**
 * TEST ONLY. Makes ONE chat request through the REAL provider chain (AiModelClientFactory::for('content_generation', 1): the real
 * resolver, the real DeepSeek and Gemini clients, the real fallback chain and the real governor) with the provider HTTP answers faked
 * from the `gov_script` table, so a test can change what each "provider" answers while workers are running. No network, no key, no cost.
 *
 * `mode` chain  -> asks the chain; records which provider answered, or the exception that came out.
 * `mode` hold   -> asks the GOVERNOR directly for a slot of `provider`, holds it `seconds`, gives it back (or `crash`: the process
 *                  is killed while holding it). Records when it held it, so overlap can be measured.
 *
 * Every faked HTTP request and every hold is a row in `probe_calls`; the outcome of a job is a row in `probe_runs`.
 */
class GovernedChainProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 300;

    public function __construct(public string $id, public string $mode = 'chain', public string $provider = 'deepseek', public float $seconds = 1.0, public bool $crash = false, public int $tenant = 1)
    {
        $this->onConnection('ai_docs')->onQueue('ai-docs');
    }

    public function handle(): void
    {
        $started = microtime(true);
        $detail = $this->mode === 'hold' ? $this->hold() : $this->chain();

        DB::table('probe_runs')->insert([
            'job_id' => $this->id, 'pool' => $this->mode, 'pid' => getmypid(), 'queued_at' => $started, 'started_at' => $started,
            'finished_at' => microtime(true), 'peak_mb' => 0, 'detail' => mb_substr($detail, 0, 250),
        ]);
    }

    private function chain(): string
    {
        // A long-lived worker keeps its HTTP factory and fakes pile up on it: start every job from a clean one.
        app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Facade::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);

        $log = function (string $provider, int $status, string $note = '') {
            DB::table('probe_calls')->insert(['job_key' => $provider, 'attempt' => $status, 'pid' => getmypid(), 'started_at' => microtime(true), 'finished_at' => microtime(true), 'result' => $note ?: 'http ' . $status]);
        };
        $answer = function (string $provider) use ($log) {
            $row = DB::table('gov_script')->where('provider', $provider)->first();
            $mode = $row->mode ?? 'ok';
            $delay = (float) ($row->delay ?? 0);

            if ($delay > 0) {
                usleep((int) ($delay * 1_000_000));
            }

            if ($mode === 'conn') {
                $log($provider, 0, 'connection failed');
                throw new ConnectionException('cURL error 7: Failed to connect to ' . $provider);
            }

            if ($mode === 'status') {
                $log($provider, (int) $row->status);

                return Http::response('{"error":{"message":"scripted ' . (int) $row->status . '"}}', (int) $row->status, $row->retry_after ? ['Retry-After' => (string) (int) $row->retry_after] : []);
            }

            $log($provider, 200);

            return $provider === 'deepseek'
                ? Http::response(['choices' => [['message' => ['content' => 'ANSWER-deepseek']]]], 200)
                : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ANSWER-gemini']]], 'finishReason' => 'STOP']]], 200);
        };

        Http::fake([
            'api.deepseek.com/*' => fn () => $answer('deepseek'),
            'generativelanguage.googleapis.com/*' => fn () => $answer('gemini'),
        ]);
        Http::preventStrayRequests();

        try {
            $text = app(\App\Domain\AI\Configuration\AiModelClientFactory::class)
                ->for('content_generation', $this->tenant)
                ->chat([['role' => 'user', 'content' => 'hi']], null, 50, null, false, 10);

            return 'answered:' . $text;
        } catch (\Throwable $e) {
            return 'error:' . class_basename($e) . ': ' . preg_replace('/\s+/', ' ', $e->getMessage());
        }
    }

    private function hold(): string
    {
        $governor = new \App\Domain\AI\Governor\ProviderGovernor();
        $config = new \App\Domain\AI\Configuration\ResolvedAiConfiguration(provider: $this->provider, model: 'm', apiKey: 'dummy', source: 'module', keyId: 11, module: 'content_generation');
        $admission = $governor->admit($config, true);

        if ($admission === null) {
            return 'refused:' . ($governor->lastSkip()['reason'] ?? '?');
        }

        $callId = DB::table('probe_calls')->insertGetId(['job_key' => 'hold:' . $this->provider, 'attempt' => 0, 'pid' => getmypid(), 'started_at' => microtime(true), 'result' => 'holding']);
        usleep((int) ($this->seconds * 1_000_000));

        if ($this->crash) {
            // Dies holding the slot: no release, no finally, nothing.
            exec('taskkill /PID ' . getmypid() . ' /F 2>&1');
            sleep(5);
        }

        DB::table('probe_calls')->where('id', $callId)->update(['finished_at' => microtime(true), 'result' => 'released']);
        $governor->success($admission);

        return 'held';
    }
}
