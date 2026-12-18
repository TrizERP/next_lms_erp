<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Configuration\AiConfigurationResolver;
use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Configuration\CredentialInspector;
use App\Domain\AI\Configuration\ModelCatalog;
use App\Domain\AI\Configuration\ProviderCatalog;
use App\Domain\AI\Configuration\ProviderCompatibility;
use App\Domain\AI\Configuration\ProviderModelDiscovery;
use App\Domain\AI\Support\AiAuditLogger;
use App\Http\Controllers\AI\AiConfigurationController;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AiConfigurationStorePlainAndMultipleKeysTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        Schema::create('ai_api_keys', function (Blueprint $table) {
            $table->increments('id');
            $table->string('account_email')->nullable();
            $table->string('api_type', 100);
            $table->string('ai_module', 100)->nullable();
            $table->string('model', 120)->nullable();
            $table->integer('priority')->nullable();
            $table->text('api_key');
            $table->string('api_limit', 50)->nullable();
            $table->tinyInteger('status')->default(1);
            $table->integer('sub_institute_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('ai_models', function (Blueprint $table) {
            $table->increments('id');
            $table->string('provider', 50);
            $table->string('model_id', 120);
            $table->string('label', 120);
            $table->integer('max_output_tokens')->nullable();
            $table->decimal('input_cost_per_1k', 10, 4)->nullable();
            $table->decimal('output_cost_per_1k', 10, 4)->nullable();
            $table->integer('sort_order')->default(0);
            $table->tinyInteger('status')->default(1);
            $table->integer('sub_institute_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function test_store_allows_multiple_keys_stores_exact_plain_key_and_resolves_priority_first(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'models' => [['name' => 'models/gemini-3.8-flash']],
            ], 200),
        ]);

        $controller = $this->makeController();
        $scope = $this->adminScope(1);

        $firstKey = 'AQ.FirstGeminiKey1234567890';
        $req1 = $this->makeRequest('POST', '/api/ai/configuration', [
            'ai_module' => 'content_generation',
            'provider' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'api_key' => $firstKey,
            'priority' => 1,
            'status' => 1,
        ], $scope);

        $res1 = $controller->store($req1);
        $this->assertSame(201, $res1->getStatusCode(), json_encode($res1->getData(true)));
        $id1 = (int) $res1->getData(true)['data']['configuration']['id'];
        $this->assertSame($firstKey, DB::table('ai_api_keys')->where('id', $id1)->value('api_key'));

        // Adding a second distinct key for the same module and provider must succeed (never 409)
        $secondKey = 'AQ.SecondGeminiKey9876543210';
        $req2 = $this->makeRequest('POST', '/api/ai/configuration', [
            'ai_module' => 'content_generation',
            'provider' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'api_key' => $secondKey,
            'priority' => 1,
            'status' => 1,
        ], $scope);

        $res2 = $controller->store($req2);
        $this->assertSame(201, $res2->getStatusCode(), json_encode($res2->getData(true)));
        $payload2 = $res2->getData(true);
        $id2 = (int) $payload2['data']['configuration']['id'];

        // Exact plain key stored in DB (never enc:v1:), and masked preview in response
        $this->assertSame($secondKey, DB::table('ai_api_keys')->where('id', $id2)->value('api_key'));
        $this->assertStringNotContainsString($secondKey, json_encode($payload2));

        // Priority 1 belongs to new key; old key shifted cleanly to priority 2 fallback
        $this->assertSame(1, (int) DB::table('ai_api_keys')->where('id', $id2)->value('priority'));
        $this->assertSame(2, (int) DB::table('ai_api_keys')->where('id', $id1)->value('priority'));

        $chain = app(AiConfigurationResolver::class)->resolveChain('content_generation', 1);
        $this->assertCount(2, $chain);
        $this->assertSame($secondKey, $chain[0]->apiKey);
        $this->assertSame($firstKey, $chain[1]->apiKey);

        // Resubmitting the exact same key updates the row cleanly instead of duplicating or 409
        $reqDup = $this->makeRequest('POST', '/api/ai/configuration', [
            'ai_module' => 'content_generation',
            'provider' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'api_key' => $secondKey,
            'priority' => 1,
            'status' => 1,
        ], $scope);
        $resDup = $controller->store($reqDup);
        $this->assertSame(200, $resDup->getStatusCode());
        $this->assertSame(2, DB::table('ai_api_keys')->count());
        $this->assertSame($secondKey, DB::table('ai_api_keys')->where('id', $id2)->value('api_key'));

        // Updating via PUT also stores exact plain key without enc:v1:
        $thirdKey = 'AQ.UpdatedGeminiKey5555555555';
        $reqUpd = $this->makeRequest('PUT', "/api/ai/configuration/{$id1}", [
            'ai_module' => 'content_generation',
            'provider' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'api_key' => $thirdKey,
            'priority' => 1,
            'status' => 1,
        ], $scope);
        $resUpd = $controller->update($reqUpd, $id1);
        $this->assertSame(200, $resUpd->getStatusCode());
        $this->assertSame($thirdKey, DB::table('ai_api_keys')->where('id', $id1)->value('api_key'));
    }

    public function test_verify_and_index_classify_expired_exhausted_and_ended_keys(): void
    {
        $controller = $this->makeController();
        $scope = $this->adminScope(1);

        // 1. Live verify detecting an expired Gemini key
        $expiredId = DB::table('ai_api_keys')->insertGetId([
            'ai_module' => 'content_generation',
            'api_type' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'priority' => 1,
            'api_key' => 'AQ.ExpiredKey0000000000',
            'status' => 1,
            'sub_institute_id' => 1,
        ]);

        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push([
                'error' => [
                    'code' => 400,
                    'message' => 'API key expired. Please renew the API key.',
                    'status' => 'INVALID_ARGUMENT',
                    'details' => [['reason' => 'API_KEY_EXPIRED']],
                ],
            ], 400)
            ->push([
                'error' => [
                    'code' => 429,
                    'message' => 'You exceeded your current quota, please check your plan and billing details.',
                    'status' => 'RESOURCE_EXHAUSTED',
                ],
            ], 429);

        $resExpired = $controller->verify($this->makeRequest('POST', "/api/ai/configuration/{$expiredId}/verify", [], $scope), $expiredId);
        $this->assertSame(200, $resExpired->getStatusCode());
        $credExpired = $resExpired->getData(true)['data']['credential'];
        $this->assertSame('expired', $credExpired['status']);
        $this->assertSame('Expired', $credExpired['label']);

        // 2. Live verify detecting exhausted quota / ended credits (429 RESOURCE_EXHAUSTED)
        $quotaId = DB::table('ai_api_keys')->insertGetId([
            'ai_module' => 'lesson_planning',
            'api_type' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'priority' => 1,
            'api_key' => 'AQ.QuotaEndedKey00000000',
            'status' => 1,
            'sub_institute_id' => 1,
        ]);

        $resQuota = $controller->verify($this->makeRequest('POST', "/api/ai/configuration/{$quotaId}/verify", [], $scope), $quotaId);
        $this->assertSame(200, $resQuota->getStatusCode());
        $credQuota = $resQuota->getData(true)['data']['credential'];
        $this->assertSame('exhausted', $credQuota['status']);
        $this->assertSame('Quota Ended', $credQuota['label']);

        // 3. Retired / stopped row (status = 0) reports Ended when no error cached
        $endedId = DB::table('ai_api_keys')->insertGetId([
            'ai_module' => 'assessment_ai',
            'api_type' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'priority' => 1,
            'api_key' => 'AQ.EndedKey000000000000',
            'status' => 0,
            'sub_institute_id' => 1,
        ]);

        // Index reads cached verdicts + DB status cleanly
        $indexRes = $controller->index($this->makeRequest('GET', '/api/ai/configuration', [], $scope));
        $this->assertSame(200, $indexRes->getStatusCode());
        $byId = collect($indexRes->getData(true)['data']['configurations'])->keyBy('id');

        $this->assertSame('Expired', $byId[$expiredId]['credential']['label']);
        $this->assertSame('Quota Ended', $byId[$quotaId]['credential']['label']);
        $this->assertSame('Ended', $byId[$endedId]['credential']['label']);
    }

    private function makeController(): AiConfigurationController
    {
        $admin = $this->createMock(AdministratorCheck::class);
        $admin->method('isAdministrator')->willReturn(true);

        $audit = $this->getMockBuilder(AiAuditLogger::class)->disableOriginalConstructor()->getMock();

        return new AiConfigurationController(
            app(AiModuleRegistry::class),
            app(ProviderCatalog::class),
            app(ModelCatalog::class),
            app(AiConfigurationResolver::class),
            $audit,
            app(ProviderCompatibility::class),
            app(CredentialInspector::class),
            app(ProviderModelDiscovery::class),
            $admin,
        );
    }

    private function adminScope(int $institute): McpRequestContext
    {
        return new McpRequestContext(
            userId: 7013,
            role: 'admin',
            selectedInstituteId: $institute,
            allowedInstituteIds: [$institute],
            userProfileId: 1,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: true,
            isStudent: false,
        );
    }

    private function makeRequest(string $method, string $uri, array $body, McpRequestContext $scope): Request
    {
        $request = Request::create($uri, $method, $body);
        $request->attributes->set('mcp_context', $scope);

        return $request;
    }
}
