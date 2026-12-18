<?php

namespace App\Domain\AI\Configuration;

/**
 * Whether a credential can really be used — as a status an administrator can read.
 *
 * A row existing in `ai_api_keys` proves somebody pasted something. It does not prove the
 * provider accepts it. This asks the provider (through `ProviderModelDiscovery`, which caches
 * the answer) and reports one of:
 *
 *   ready        the provider accepted the key
 *   present      a key is stored, and there is no verdict on it — not checked yet, the provider
 *                could not be reached, or it has no way to check one
 *   invalid      the provider rejected the key
 *   absent       there is no key
 *
 * It returns a label and a sentence, never the key, and never anything derived from it beyond
 * the verdict.
 */
final class CredentialInspector
{
    public function __construct(private readonly ProviderModelDiscovery $discovery)
    {
    }

    /**
     * @param  bool  $live  Ask the provider when no verdict is cached. False reads the cache only.
     * @return array{status:string, label:string, detail:string|null}
     */
    public function inspect(string $provider, ?string $apiKey, bool $live = true): array
    {
        $apiKey = $apiKey === null ? '' : trim($apiKey);

        if ($apiKey === '' || $apiKey === '-') {
            return [
                'status' => 'absent',
                'label' => 'Absent',
                'detail' => 'No API key is stored for this provider.',
            ];
        }

        $verdict = $live
            ? $this->discovery->verify($provider, $apiKey)
            : $this->discovery->cachedVerdict($provider, $apiKey);

        return $this->describe($verdict);
    }

    /**
     * @param  array{status:string, message:string|null}|null  $verdict
     * @return array{status:string, label:string, detail:string|null}
     */
    public function describe(?array $verdict): array
    {
        $status = $verdict['status'] ?? null;

        return match ($status) {
            'valid' => [
                'status' => 'ready',
                'label' => 'Connected',
                'detail' => $verdict['message'] ?? 'The provider accepted this key.',
            ],
            'expired' => [
                'status' => 'expired',
                'label' => 'Expired',
                'detail' => $verdict['message'] ?? 'This API key has expired. Please renew or replace it.',
            ],
            'exhausted' => [
                'status' => 'exhausted',
                'label' => 'Quota Ended',
                'detail' => $verdict['message'] ?? 'Usage quota or credits for this API key have ended.',
            ],
            'invalid' => [
                'status' => 'invalid',
                'label' => 'Expired / Invalid',
                'detail' => $verdict['message'] ?? 'The provider rejected this API key.',
            ],
            'unreachable' => [
                'status' => 'present',
                'label' => 'Stored, not verified',
                'detail' => $verdict['message'] ?? 'The provider could not be reached to check this key.',
            ],
            'unverified' => [
                'status' => 'present',
                'label' => 'Stored, not verified',
                'detail' => $verdict['message'] ?? 'This provider has no way to check a key without a generation call.',
            ],
            default => [
                'status' => 'present',
                'label' => 'Stored, not verified',
                'detail' => 'A key is stored; it has not been checked with the provider yet.',
            ],
        };
    }

    /**
     * Combine discovery verdict with runtime governor health and database row status so
     * stopped, expired, or quota-exhausted keys read honestly instead of looking healthy.
     *
     * @param  array{status:string, label:string, detail:string|null}  $credential
     * @param  array{state?:string, kind?:?string, last_failure_kind?:?string, last_failure_http?:?int, last_failure_reason?:?string, active_failure?:bool}|null  $circuit
     * @return array{status:string, label:string, detail:string|null}
     */
    public function withRuntimeState(array $credential, ?array $circuit, int $rowStatus = 1): array
    {
        if (in_array($credential['status'], ['expired', 'exhausted', 'invalid', 'absent'], true)) {
            return $credential;
        }

        if ($circuit !== null && ! empty($circuit['active_failure'])) {
            $http = (int) ($circuit['last_failure_http'] ?? 0);
            $reason = trim((string) ($circuit['last_failure_reason'] ?? ''));

            if ($http === 402 || $http === 429 || preg_match('/quota|billing|balance|credit|RESOURCE_EXHAUSTED|limit:\s*0/i', $reason) === 1) {
                return [
                    'status' => 'exhausted',
                    'label' => 'Quota Ended',
                    'detail' => $reason !== '' ? $reason : 'Usage quota or credits for this API key have ended.',
                ];
            }

            return [
                'status' => 'expired',
                'label' => 'Expired',
                'detail' => $reason !== '' ? $reason : 'This API key stopped working or was rejected by the provider.',
            ];
        }

        if ($rowStatus !== 1) {
            return [
                'status' => 'ended',
                'label' => 'Ended',
                'detail' => 'This configuration is retired / stopped.',
            ];
        }

        return $credential;
    }
}
