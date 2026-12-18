<?php

namespace Tests\Unit;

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
use Illuminate\Http\Request;
use ReflectionClass;
use Tests\TestCase;

final class AiConfigurationAuthorizationTest extends TestCase
{
    public function test_non_administrators_cannot_write_provider_or_model_configuration(): void
    {
        $administrators = $this->createMock(AdministratorCheck::class);
        $administrators->method('isAdministrator')->willReturn(false);

        $controller = new AiConfigurationController(
            $this->unusedDependency(AiModuleRegistry::class),
            $this->unusedDependency(ProviderCatalog::class),
            $this->unusedDependency(ModelCatalog::class),
            $this->unusedDependency(AiConfigurationResolver::class),
            $this->unusedDependency(AiAuditLogger::class),
            $this->unusedDependency(ProviderCompatibility::class),
            $this->unusedDependency(CredentialInspector::class),
            $this->unusedDependency(ProviderModelDiscovery::class),
            $administrators,
        );

        $request = Request::create('/api/ai/configuration', 'POST');
        $request->attributes->set('mcp_context', new McpRequestContext(
            userId: 7,
            role: 'staff',
            selectedInstituteId: 12,
            allowedInstituteIds: [12],
            userProfileId: 4,
            clientId: null,
            academicYear: null,
            termId: null,
            isAdmin: false,
            isStudent: false,
        ));

        $responses = [
            $controller->store($request),
            $controller->reorder($request),
            $controller->verify($request, 1),
            $controller->update($request, 1),
            $controller->destroy($request, 1),
            $controller->storeModel($request),
            $controller->updateModel($request, 1),
        ];

        foreach ($responses as $response) {
            $this->assertSame(403, $response->getStatusCode());
        }
    }

    /** These dependencies must not be used when the administrator check denies the request. */
    private function unusedDependency(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
