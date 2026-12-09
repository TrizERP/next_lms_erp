<?php

namespace Tests\Unit\Intelligence;

use App\Http\Middleware\CacheApiResponse;
use App\Http\Middleware\RequireApiJwt;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Two shared layers sit in front of every `api/*` route: the user-JWT guard and the response cache. Both
 * once caught the gateway's URLs by accident, so this pins that they now leave them alone.
 */
class GatewayRouteGuardsTest extends TestCase
{
    use GatewayHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();
        // The real guard configuration, not a copy of it.
        Container::getInstance()->instance('config', new Repository(['api_guard' => require dirname(__DIR__, 3) . '/config/api_guard.php']));
    }

    public function test_the_user_jwt_guard_does_not_demand_a_user_token_on_gateway_urls(): void
    {
        $guard = new RequireApiJwt();

        foreach (['models', 'generate', 'recommend', 'jobs/abc123'] as $path) {
            $this->assertFalse(
                $guard->isProtected(Request::create('/api/intelligence/v1/' . $path, 'GET')),
                "/api/intelligence/v1/{$path} authenticates itself and must not be gated by the user-JWT guard"
            );
        }
    }

    public function test_the_guard_still_protects_the_legacy_intelligence_urls_it_was_written_for(): void
    {
        $guard = new RequireApiJwt();

        $this->assertTrue($guard->isProtected(Request::create('/api/intelligence/anything', 'GET')));
    }

    public function test_the_response_cache_never_stores_gateway_responses(): void
    {
        $cacheable = new \ReflectionMethod(CacheApiResponse::class, 'autoCacheable');
        $middleware = new CacheApiResponse();

        $get = fn (string $path): bool => $cacheable->invoke($middleware, Request::create($path, 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer x.y.z']));

        $this->assertFalse($get('/api/intelligence/v1/models'), 'a cached hit would skip auth, quota and metering, and its key has no tenant');
        // The cache still works for ordinary reads, so this proves the skip is specific.
        $this->assertTrue($get('/api/some-ordinary-list'));
    }
}
