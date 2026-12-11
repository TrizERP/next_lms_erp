<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Unified KG Phase 1 — BrainAuthenticate's new is_service branch.
 *
 * Scoped deliberately to payloads that return BEFORE roleFor() runs
 * (is_student refusal, is_service acceptance): roleFor()'s own profile/
 * admin resolution queries tbluserprofilemaster via SchemaCache, and this
 * installation's test environment is NOT pointed at an isolated database
 * (phpunit.xml's sqlite override is commented out) — so this suite stays
 * on the two branches that make no query at all, rather than risk a read
 * against whatever database is actually configured.
 */
class BrainAuthenticateServiceCallerTest extends TestCase
{
    private function registerDummyRoute(): void
    {
        Route::middleware(['brain.auth'])
            ->get('/__test/brain-gated', function (Request $request) {
                return response()->json([
                    'userId' => $request->attributes->get('auth.userId'),
                    'tenantId' => $request->attributes->get('auth.tenantId'),
                    'role' => $request->attributes->get('auth.role'),
                    'isService' => $request->attributes->get('auth.isService'),
                ]);
            });
    }

    private function signedToken(array $payload): string
    {
        $secret = (string) config('app.key');
        $header64 = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload64 = $this->base64UrlEncode(json_encode($payload));
        $signature64 = $this->base64UrlEncode(hash_hmac('sha256', $header64.'.'.$payload64, $secret, true));

        return $header64.'.'.$payload64.'.'.$signature64;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public function test_a_service_claim_is_authenticated_as_viewer_and_marked_as_a_service_caller(): void
    {
        $this->registerDummyRoute();

        $token = $this->signedToken([
            'id' => 'service:k12-competency-reader',
            'sub_institute_id' => 329,
            'is_service' => true,
        ]);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/__test/brain-gated')
            ->assertOk()
            ->assertJson([
                'userId' => 'service:k12-competency-reader',
                'tenantId' => '329',
                'role' => 'viewer',
                'isService' => true,
            ]);
    }

    public function test_a_service_claim_is_never_elevated_by_an_is_admin_or_profile_claim(): void
    {
        $this->registerDummyRoute();

        $token = $this->signedToken([
            'id' => 'service:spoofed',
            'sub_institute_id' => 329,
            'is_service' => true,
            'is_admin' => 1,
            'user_profile_id' => 1,
        ]);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/__test/brain-gated')
            ->assertOk()
            ->assertJson(['role' => 'viewer']);
    }

    public function test_a_student_claim_is_still_refused_exactly_as_before(): void
    {
        $this->registerDummyRoute();

        $token = $this->signedToken([
            'id' => 'student-1',
            'sub_institute_id' => 329,
            'is_student' => true,
        ]);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/__test/brain-gated')
            ->assertStatus(403)
            ->assertJson(['error' => 'brain_forbidden']);
    }

    public function test_no_token_is_still_refused_exactly_as_before(): void
    {
        $this->registerDummyRoute();

        $this->getJson('/__test/brain-gated')
            ->assertStatus(401)
            ->assertJson(['error' => 'brain_unauthenticated']);
    }
}
