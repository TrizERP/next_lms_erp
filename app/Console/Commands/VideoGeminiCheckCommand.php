<?php

namespace App\Console\Commands;

use App\Services\VideoGeneration\VideoGeminiKey;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Checks the LOCAL DEVELOPMENT Gemini key (VIDEO_LOCAL_GEMINI_API_KEY) with two tiny requests: the model list (no generation quota), then one
 * one-token generateContent on the planning model from the central configuration. Runs only when APP_ENV is local and never reads the database.
 *
 * It prints the HTTP status class, whether the model is available and, for a failure, a plain-words category (invalid key, permission or API disabled,
 * model not found, quota or rate limit). It never prints the key (only a masked preview) and never prints a response body: only a short upper-case
 * Google error code such as PERMISSION_DENIED.
 *
 *   php artisan video:gemini-check
 */
class VideoGeminiCheckCommand extends Command
{
    protected $signature = 'video:gemini-check';

    protected $description = 'Check the local development Gemini key for video planning (local environment only; two tiny requests).';

    public function handle(): int
    {
        if (!app()->environment('local')) {
            $this->error('This check runs only in the local environment.');

            return self::FAILURE;
        }
        $key = VideoGeminiKey::local();
        if ($key === null) {
            $this->warn('No local Gemini key is in use.');
            $this->line('Set VIDEO_LOCAL_GEMINI_ENABLED=true and VIDEO_LOCAL_GEMINI_API_KEY in this machine\'s .env (APP_ENV must be local).');

            return self::FAILURE;
        }
        $this->line('Local Gemini key: configured, ' . VideoGeminiKey::mask($key));

        $base = rtrim((string) config('ai.provider.gemini.base_url'), '/');
        $model = preg_replace('#^models/#', '', trim((string) config('ai.provider.gemini.model'))) ?? '';
        $this->line('Planning model: ' . ($model === '' ? 'not set in the central configuration' : $model));

        // 1. The model list: spends no generation quota.
        $ok = true;
        $listing = $this->attempt(fn () => Http::withHeaders(['x-goog-api-key' => $key])->timeout(15)->connectTimeout(6)->get($base . '/models', ['pageSize' => 1000]));
        $available = false;
        if ($listing instanceof Response) {
            $this->report('Model list', $listing);
            $ok = $listing->successful() && $ok;
            if ($listing->successful()) {
                foreach ((array) $listing->json('models') as $m) {
                    $methods = (array) ($m['supportedGenerationMethods'] ?? []);
                    if (is_array($m) && ($m['name'] ?? null) === 'models/' . $model && in_array('generateContent', $methods, true)) {
                        $available = true;
                    }
                }
                $this->line('Model available: ' . ($available ? 'yes' : 'no'));
                $ok = $available && $ok;
            }
        } else {
            $this->line('Model list: could not reach Google (' . $listing . ').');
            $ok = false;
        }

        // 2. One request that generates one token.
        if ($model !== '') {
            $reply = $this->attempt(fn () => Http::withHeaders(['x-goog-api-key' => $key])->timeout(30)->connectTimeout(6)->post($base . '/models/' . $model . ':generateContent', [
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with OK']]]],
                'generationConfig' => ['maxOutputTokens' => 1],
            ]));
            if ($reply instanceof Response) {
                $this->report('Test request', $reply);
                $ok = $reply->successful() && $ok;
            } else {
                $this->line('Test request: could not reach Google (' . $reply . ').');
                $ok = false;
            }
        } else {
            $ok = false;
        }

        $ok ? $this->info('The local Gemini key works for video planning.') : $this->error('The local Gemini key is not ready for video planning.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** The response, or a short safe reason when Google could not be reached. */
    private function attempt(callable $request): Response|string
    {
        try {
            return $request();
        } catch (ConnectionException) {
            return 'network error or timeout';
        } catch (\Throwable) {
            return 'request failed';
        }
    }

    private function report(string $what, Response $r): void
    {
        $c = self::categorise($r->status(), $r->successful() ? [] : (array) $r->json(), $r->successful() ? '' : $r->body());
        $this->line($what . ': HTTP ' . $r->status() . ' (' . $c['class'] . ')' . ($c['category'] === 'ok' ? '' : ': ' . $c['label'] . ($c['code'] !== '' ? ' [' . $c['code'] . ']' : '')));
    }

    /**
     * Turns an HTTP status (and Google's error object) into a category. Returns only fixed phrases and a whitelisted upper-case error code, never any
     * part of the response text.
     *
     * @param array<string,mixed> $json the decoded error body (or [])
     * @return array{class:string,category:string,label:string,code:string}
     */
    public static function categorise(int $status, array $json = [], string $body = ''): array
    {
        $class = intdiv($status, 100) . 'xx';
        $error = (array) ($json['error'] ?? []);
        $code = strtoupper((string) ($error['status'] ?? ''));
        $code = preg_match('/^[A-Z_]{3,40}$/', $code) === 1 ? $code : '';
        $reasons = [];
        foreach ((array) ($error['details'] ?? []) as $d) {
            if (is_array($d) && is_string($d['reason'] ?? null) && preg_match('/^[A-Z_]{3,40}$/', $d['reason']) === 1) {
                $reasons[] = $d['reason'];
            }
        }
        if ($reasons !== []) {
            $code = $reasons[0];
        }

        if ($status >= 200 && $status < 300) {
            return ['class' => $class, 'category' => 'ok', 'label' => 'ok', 'code' => ''];
        }
        $out = static fn (string $category, string $label) => ['class' => $class, 'category' => $category, 'label' => $label, 'code' => $code];

        return match (true) {
            $status === 401, $status === 400 && (in_array('API_KEY_INVALID', $reasons, true) || stripos($body, 'API key not valid') !== false) => $out('invalid_key', 'the key is invalid'),
            $status === 400 => $out('bad_request', 'the request was refused as invalid'),
            $status === 403 && in_array('SERVICE_DISABLED', $reasons, true) => $out('api_disabled', 'the Generative Language API is not enabled for this key\'s project'),
            $status === 403 => $out('permission_denied', 'permission denied (key restrictions, API not enabled, or region)'),
            $status === 404 => $out('model_not_found', 'the model was not found for this key'),
            $status === 429 => stripos($body, 'free_tier') !== false || stripos($body, 'FreeTier') !== false
                ? $out('quota_free_tier', 'free tier quota or rate limit reached')
                : $out('quota_or_rate_limit', 'quota or rate limit reached (billing or rate limit)'),
            $status >= 500 => $out('google_unavailable', 'Google is unavailable or overloaded'),
            default => $out('other', 'unexpected answer'),
        };
    }
}
