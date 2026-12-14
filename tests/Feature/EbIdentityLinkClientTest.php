<?php

namespace Tests\Feature;

use App\Services\Integrations\EbIdentityLinkClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Unified KG Phase 1 — EbIdentityLinkClient, the piece that resolves "which
 * G2G institute is this K-12 institute" before G2GCompetencyGraphClient is
 * ever called. Same discipline as this file would have followed for
 * G2GCompetencyGraphClient itself: an unconfigured credential returns the
 * explicit `unavailable` shape, never a fabricated answer.
 *
 * Uses Http::fake() throughout — no real network call, no database access.
 */
class EbIdentityLinkClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.eb.base_url' => null, 'services.eb.token' => null]);
    }

    public function test_an_unconfigured_client_reports_unavailable_without_a_network_call(): void
    {
        Http::fake();

        $client = new EbIdentityLinkClient();
        $result = $client->resolveG2gInstituteId(329);

        $this->assertFalse($client->isConfigured());
        $this->assertFalse($result['ok']);
        $this->assertSame('unavailable', $result['source']);
        $this->assertNull($result['g2gSubInstituteId']);
        $this->assertStringContainsString('EB_API_BASE_URL', (string) $result['error']);

        Http::assertNothingSent();
    }

    public function test_a_confirmed_link_resolves_the_g2g_institute_id(): void
    {
        config(['services.eb.base_url' => 'https://eb.test', 'services.eb.token' => 'fake-token']);

        Http::fake([
            'eb.test/*' => Http::response([
                'found' => true, 'k12' => 329, 'g2g' => 1000018, 'eb' => null,
            ], 200),
        ]);

        $result = (new EbIdentityLinkClient())->resolveG2gInstituteId(329);

        $this->assertTrue($result['ok']);
        $this->assertSame(1000018, $result['g2gSubInstituteId']);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fake-token')
            && str_contains($request->url(), 'identity-links/organization')
            && $request['system'] === 'k12'
            && $request['sub_institute_id'] === 329);
    }

    public function test_an_unconfirmed_link_resolves_to_null_without_being_an_error(): void
    {
        config(['services.eb.base_url' => 'https://eb.test', 'services.eb.token' => 'fake-token']);

        Http::fake(['eb.test/*' => Http::response(['found' => false], 200)]);

        $result = (new EbIdentityLinkClient())->resolveG2gInstituteId(1);

        $this->assertTrue($result['ok']);
        $this->assertNull($result['g2gSubInstituteId']);
    }

    public function test_eb_refusing_the_credential_is_reported_honestly(): void
    {
        config(['services.eb.base_url' => 'https://eb.test', 'services.eb.token' => 'bad-token']);

        Http::fake(['eb.test/*' => Http::response(['error' => 'unknown_credential'], 401)]);

        $result = (new EbIdentityLinkClient())->resolveG2gInstituteId(1);

        $this->assertFalse($result['ok']);
        $this->assertSame('eb_live', $result['source']);
        $this->assertNull($result['g2gSubInstituteId']);
        $this->assertStringContainsString('unknown_credential', (string) $result['error']);
    }
}
