<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * TEST ONLY: stands in for a generation job when the queue pools are load-tested. It routes exactly like the real jobs (pool `docs`
 * -> ai_docs/ai-docs, `decks` -> ai_decks/ai-decks, `legacy` -> the old shared course-presentation queue), "calls the AI provider"
 * through a FAKED HTTP response that takes `$seconds` (a provider that is slow, not a CPU burner), and writes when it started and
 * finished, and in which worker process, to `probe_runs` so the test can measure concurrency, waiting time, duplicates and losses.
 * Mode `chain` instead records which providers the AI configuration resolves to for school 1 / content_generation.
 */
class ProbeAiJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 600;
    public int $uniqueFor = 600;

    public float $queuedAt;

    public function __construct(public string $id, public string $pool, public float $seconds = 1.0, public string $mode = 'sleep')
    {
        $this->queuedAt = microtime(true);
        [$connection, $queue] = match ($pool) {
            'docs' => ['ai_docs', 'ai-docs'],
            'decks' => ['ai_decks', 'ai-decks'],
            default => ['course_presentation', 'course-presentation'],
        };
        $this->onConnection($connection)->onQueue($queue);
    }

    public function uniqueId(): string
    {
        return 'probe:' . $this->id;
    }

    public function handle(): void
    {
        $started = microtime(true);
        $detail = null;

        if ($this->mode === 'chain') {
            $chain = app(\App\Domain\AI\Configuration\AiModelClientFactory::class)->chainFor('content_generation', 1);
            $detail = implode('>', array_map(fn ($c) => $c->provider, $chain));
        } else {
            $seconds = $this->seconds;
            // A long-lived worker keeps its HTTP factory, and fakes accumulate on it: start every job from a clean one.
            app()->forgetInstance(\Illuminate\Http\Client\Factory::class);
            \Illuminate\Support\Facades\Facade::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
            Http::fake(['*' => function () use ($seconds) {
                usleep((int) ($seconds * 1_000_000));

                return Http::response(['choices' => [['message' => ['content' => 'ok']]]], 200);
            }]);
            Http::post('https://api.deepseek.com/chat/completions', ['model' => 'mock'])->throw();
        }

        DB::table('probe_runs')->insert([
            'job_id' => $this->id,
            'pool' => $this->pool,
            'pid' => getmypid(),
            'queued_at' => $this->queuedAt,
            'started_at' => $started,
            'finished_at' => microtime(true),
            'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'detail' => $detail,
        ]);
    }
}
