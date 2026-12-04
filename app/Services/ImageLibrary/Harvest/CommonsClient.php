<?php

namespace App\Services\ImageLibrary\Harvest;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The only code that talks to Wikimedia Commons for the Image Library harvest.
 *
 * It behaves the way Wikimedia's policy asks, and stops when it is told to:
 *   - a User-Agent that names a contact (the same setting the picture search uses, pal_content.image.user_agent). Measured here
 *     in October: 4 of 4 uncached files were refused without one and 4 of 4 served with one.
 *   - one request at a time, with a gap after each, so a few thousand files are never a burst.
 *   - `maxlag`, so a busy cluster is left alone: "maxlag" answers wait and retry.
 *   - 429 means wait the Retry-After it names, then try again, a few times. Several refusals in a row mean the address is being
 *     blocked, and `blocked()` turns true so the caller can stop the whole run instead of making it worse.
 *
 * Downloads only come from *.wikimedia.org over https: the URL arrives in an API answer, and nothing that arrives in an answer is
 * fetched blindly.
 */
final class CommonsClient
{
    private float $lastApiAt = 0.0;
    private float $lastDownloadAt = 0.0;
    private int $blocksInARow = 0;

    /** @var callable(int):void */
    private $sleeper;

    /**
     * @param array<string,mixed> $options  see config('image_library.harvest.commons')
     * @param (callable(int):void)|null $sleeper whole seconds to wait; replaced in tests so they do not really sleep
     */
    public function __construct(private readonly array $options = [], ?callable $sleeper = null)
    {
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function blocked(): bool
    {
        return $this->blocksInARow >= (int) ($this->options['abort_after_blocks'] ?? 5);
    }

    /**
     * Files matching a phrase, in Commons' own relevance order (each page carries `index`), or null when Commons could not answer.
     *
     * @return array<int,array<string,mixed>>|null
     */
    public function search(string $query, int $limit = 30, int $width = 1920): ?array
    {
        $params = [
            'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'maxlag' => 5,
            // bitmap|drawing = pictures and SVG drawings only: without it a third of the answer is PDFs, audio and TIFF scans.
            'generator' => 'search', 'gsrnamespace' => 6, 'gsrsearch' => $query . ' filetype:bitmap|drawing', 'gsrlimit' => max(1, min($limit, 50)),
            'prop' => 'imageinfo', 'iiprop' => 'url|size|mime|extmetadata', 'iiurlwidth' => $width,
            'iiextmetadatafilter' => 'LicenseShortName|LicenseUrl|Artist|Credit|ImageDescription|ObjectName|Categories|Restrictions',
        ];

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->pace('api');
            $response = $this->get((string) ($this->options['endpoint'] ?? 'https://commons.wikimedia.org/w/api.php'), $params, 30);
            if ($response === null) {
                return null;
            }

            if ($this->refused($response)) {
                if ($this->blocked()) {
                    return null;
                }
                $this->wait($response);
                continue;
            }
            if (!$response->successful()) {
                return null;
            }
            $this->blocksInARow = 0;

            $json = $response->json();
            if (($json['error']['code'] ?? null) === 'maxlag') {
                ($this->sleeper)(6);   // the cluster is busy: that is a reason to wait, not to fail
                continue;
            }

            $pages = $json['query']['pages'] ?? [];
            usort($pages, fn ($a, $b) => ((int) ($a['index'] ?? 0)) <=> ((int) ($b['index'] ?? 0)));

            return is_array($pages) ? array_values($pages) : [];
        }

        return null;
    }

    /** @return array{bytes:string,mime:string}|null null when it could not be fetched, is not a picture, or is too large */
    public function download(string $url): ?array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (!str_starts_with($url, 'https://') || !(str_ends_with($host, '.wikimedia.org') || $host === 'wikimedia.org')) {
            return null;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->pace('download');
            $response = $this->get($url, [], (int) ($this->options['timeout_seconds'] ?? 60));
            if ($response === null) {
                return null;
            }

            if ($this->refused($response)) {
                if ($this->blocked()) {
                    return null;
                }
                $this->wait($response);
                continue;
            }
            if (!$response->successful()) {
                return null;
            }
            $this->blocksInARow = 0;

            $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            $bytes = $response->body();
            if (!str_starts_with($mime, 'image/') || $bytes === '' || strlen($bytes) > (int) config('image_library.upload.max_kb', 20480) * 1024) {
                return null;
            }

            return ['bytes' => $bytes, 'mime' => $mime];
        }

        return null;
    }

    private function get(string $url, array $query, int $timeout): ?Response
    {
        try {
            return Http::withUserAgent($this->userAgent())->timeout($timeout)->retry(0)->get($url, $query);
        } catch (ConnectionException) {
            return null;
        }
    }

    /** 429 (slow down) and 403 (blocked) both count towards stopping: neither is cured by asking again at once. */
    private function refused(Response $response): bool
    {
        if (in_array($response->status(), [429, 403], true)) {
            $this->blocksInARow++;

            return true;
        }

        return false;
    }

    private function wait(Response $response): void
    {
        $retryAfter = (int) $response->header('Retry-After');
        ($this->sleeper)(max(5, min($retryAfter > 0 ? $retryAfter : 30, 120)));
    }

    private function pace(string $kind): void
    {
        $isApi = $kind === 'api';
        $gap = (float) ($isApi ? ($this->options['api_gap_seconds'] ?? 1.2) : ($this->options['download_gap_seconds'] ?? 2.5));
        $last = $isApi ? $this->lastApiAt : $this->lastDownloadAt;

        $wait = $gap - (microtime(true) - $last);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }

        if ($isApi) {
            $this->lastApiAt = microtime(true);
        } else {
            $this->lastDownloadAt = microtime(true);
        }
    }

    private function userAgent(): string
    {
        $configured = trim((string) config('pal_content.image.user_agent', ''));

        return $configured !== '' ? $configured : 'EduERP-ImageLibrary/1.0 (+https://github.com/TrizERP/next_lms_erp; educational content, openly licensed images only)';
    }
}
