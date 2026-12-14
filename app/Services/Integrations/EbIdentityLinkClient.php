<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Real HTTP client to EB's (hpbrain_backend) identity-links lookup — the
 * piece that makes G2GCompetencyGraphClient usable for real instead of
 * needing a hand-picked institute id: this class asks EB "which G2G
 * institute is this K-12 institute," using the confirmed
 * cross_product_organization_links row (Unified KG Phase 1), and
 * G2GCompetencyGraphClient's caller then uses that answer as the
 * X-On-Behalf-Of-Institute-Id header for the actual G2G call.
 *
 * SAME DISCIPLINE AS G2GCompetencyGraphClient, not a new pattern: when
 * EB_API_BASE_URL/EB_API_TOKEN are unset, every method here returns the
 * explicit `unavailable`/`auth_not_configured` shape below rather than
 * silently returning an empty success or inventing an institute id.
 */
class EbIdentityLinkClient
{
    private ?string $baseUrl;

    private ?string $token;

    private int $timeoutSeconds;

    public function __construct()
    {
        $this->baseUrl = $this->normalizeBaseUrl((string) config('services.eb.base_url', ''));
        $token = (string) config('services.eb.token', '');
        $this->token = $token !== '' ? $token : null;
        $this->timeoutSeconds = (int) config('services.eb.timeout', 8);
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== null && $this->token !== null;
    }

    public function configurationGap(): ?string
    {
        if ($this->baseUrl === null && $this->token === null) {
            return 'EB_API_BASE_URL and EB_API_TOKEN are not set - no EB service credential exists for this '
                .'application to call out with.';
        }
        if ($this->baseUrl === null) {
            return 'EB_API_BASE_URL is not set.';
        }
        if ($this->token === null) {
            return 'EB_API_TOKEN is not set - EB\'s identity-links endpoints require a service-account JWT issued '
                .'by EB\'s service-credential:issue command; no such credential has been provisioned for '
                .'cross-product calls.';
        }

        return null;
    }

    /**
     * The confirmed G2G sub_institute_id for this K-12 institute, or null
     * when there is no confirmed cross_product_organization_links row (or
     * the call could not be made at all).
     *
     * @return array{ok:bool, source:string, status:int|null, g2gSubInstituteId:?int, error:?string}
     */
    public function resolveG2gInstituteId(int $k12SubInstituteId): array
    {
        $result = $this->get('identity-links/organization', [
            'system' => 'k12',
            'sub_institute_id' => $k12SubInstituteId,
        ]);

        $g2gId = ($result['ok'] && ($result['data']['found'] ?? false) === true)
            ? (($result['data']['g2g'] ?? null) !== null ? (int) $result['data']['g2g'] : null)
            : null;

        return [
            'ok' => $result['ok'],
            'source' => $result['source'],
            'status' => $result['status'],
            'g2gSubInstituteId' => $g2gId,
            'error' => $result['error'],
        ];
    }

    /**
     * @return array{ok:bool, source:string, status:int|null, data:array, error:?string}
     */
    private function get(string $path, array $query = []): array
    {
        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'source' => 'unavailable',
                'status' => null,
                'data' => [],
                'error' => $this->configurationGap(),
            ];
        }

        $url = $this->baseUrl.'/api/v1/'.ltrim($path, '/');

        try {
            $response = Http::withToken((string) $this->token)
                ->acceptJson()
                ->timeout($this->timeoutSeconds)
                ->get($url, $query);

            if ($response->unauthorized() || $response->forbidden()) {
                return [
                    'ok' => false,
                    'source' => 'eb_live',
                    'status' => $response->status(),
                    'data' => [],
                    'error' => 'EB refused the credential ('.$response->status().'): '
                        .(string) ($response->json('message') ?? $response->json('error') ?? $response->body()),
                ];
            }

            if ($response->failed()) {
                return [
                    'ok' => false,
                    'source' => 'eb_live',
                    'status' => $response->status(),
                    'data' => [],
                    'error' => 'EB returned HTTP '.$response->status(),
                ];
            }

            return [
                'ok' => true,
                'source' => 'eb_live',
                'status' => $response->status(),
                'data' => (array) $response->json(),
                'error' => null,
            ];
        } catch (ConnectionException $e) {
            Log::warning('EbIdentityLinkClient: could not reach EB', [
                'url' => $url,
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'source' => 'unavailable',
                'status' => null,
                'data' => [],
                'error' => 'Could not reach EB at '.$this->baseUrl.': '.$e->getMessage(),
            ];
        } catch (RequestException $e) {
            return [
                'ok' => false,
                'source' => 'eb_live',
                'status' => $e->response?->status(),
                'data' => [],
                'error' => $e->getMessage(),
            ];
        } catch (Throwable $e) {
            Log::error('EbIdentityLinkClient: unexpected failure calling EB', [
                'url' => $url,
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'source' => 'unavailable',
                'status' => null,
                'data' => [],
                'error' => 'Unexpected error calling EB: '.$e->getMessage(),
            ];
        }
    }

    private function normalizeBaseUrl(string $url): ?string
    {
        $url = trim($url);

        return $url === '' ? null : rtrim($url, '/');
    }
}
