<?php

namespace Tests\Feature\Auth;

use Tests\TestCase;

/** api/mobile/client-log: only a signed-in app may write to the server's mobile log. */
class MobileClientLogApiTest extends TestCase
{
    public function test_it_needs_a_signed_in_token(): void
    {
        $this->postJson('api/mobile/client-log', ['event' => 'legacy_fallback', 'screen' => 'x'])->assertStatus(401);
        $this->postJson('api/mobile/client-log', ['event' => 'legacy_fallback', 'screen' => 'x', 'token' => 'forged'])->assertStatus(401);
    }
}
