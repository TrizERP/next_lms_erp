<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Configuration\AiModuleRegistry;
use App\Domain\AI\Configuration\ModelCatalog;
use App\Domain\AI\Configuration\ProviderCompatibility;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Generate\TaskRouter;
use App\Domain\Intelligence\Generate\TemplateGenerator;
use App\Domain\Intelligence\Generate\TemplateInputRules;
use App\Http\Controllers\Intelligence\GenerateController;
use App\Http\Controllers\Intelligence\ModelsController;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Everything GenerateController and ModelsController refuse BEFORE they reach a provider, a credential or the
 * catalogue. The services behind them are final and need a booted application, so they are built without their
 * constructors here: if a refusal path ever started to use one, these tests would fail loudly rather than
 * quietly call a provider.
 */
class ControllerValidationTest extends TestCase
{
    use GatewayHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();
    }

    private function bare(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private function generator(): GenerateController
    {
        return new GenerateController(
            $this->bare(AiModelClientFactory::class),
            new AiModuleRegistry(),
            $this->tasks(),
            $this->bare(TemplateGenerator::class),
            new TemplateInputRules(),
        );
    }

    /** The real task table from config, so a test cannot pass against a table production does not have. */
    private function tasks(): TaskRouter
    {
        return new TaskRouter((require dirname(__DIR__, 3) . '/config/intelligence.php')['task_capabilities']);
    }

    private function generateRequest(array $input, string $module = 'fees', array $options = []): Request
    {
        $request = Request::create('/api/intelligence/v1/generate', 'POST');
        $request->attributes->set('intelligence.envelope', new Envelope(
            '41', 'k12', $module,
            ['user_id' => '1', 'role' => 'staff', 'locale' => null, 'academic_year' => null, 'term_id' => null],
            'generate_text', 'trace-validate-01', $options + ['async' => false, 'include_sources' => true, 'language' => null], $input,
        ));
        $request->attributes->set('intelligence.tenant', 41);
        $request->attributes->set('mcp_context', new McpRequestContext(7, 'staff', 41, [41], null, null, null, null, false, false));

        return $request;
    }

    private function errorsFor(Request $request): array
    {
        try {
            $this->generator()->generate($request);
            $this->fail('The request should have been refused.');
        } catch (GatewayException $e) {
            $this->assertSame('validation_failed', $e->errorCode);

            return $e->errors ?? [];
        }
    }

    private function goodMessages(): array
    {
        return [['role' => 'user', 'content' => 'Summarise chapter 4']];
    }

    public function test_template_mode_validates_its_own_input_before_it_reaches_any_service(): void
    {
        // The template generator here has no collaborators: reaching it would be a fatal error, not a refusal.
        $errors = $this->errorsFor($this->generateRequest(['mode' => 'template']));

        $this->assertArrayHasKey('input.template_key', $errors);
        $this->assertArrayHasKey('input.purpose', $errors);
    }

    public function test_asynchronous_generation_is_refused_until_the_job_store_exists(): void
    {
        $errors = $this->errorsFor($this->generateRequest(['mode' => 'completion', 'messages' => $this->goodMessages()], 'fees', ['async' => true]));

        $this->assertArrayHasKey('options.async', $errors);
    }

    public function test_an_unknown_mode_or_no_mode_is_refused(): void
    {
        foreach ([[], ['mode' => 'streaming'], ['mode' => ['completion']]] as $input) {
            $this->assertArrayHasKey('input.mode', $this->errorsFor($this->generateRequest($input)));
        }
    }

    public function test_completion_input_is_validated_field_by_field_under_input(): void
    {
        $errors = $this->errorsFor($this->generateRequest([
            'mode' => 'completion',
            'messages' => [['role' => 'robot', 'content' => ''], ['role' => 'user', 'content' => 'ok', 'extra' => 1]],
            'max_tokens' => 5,
            'temperature' => 9,
        ]));

        foreach (['input.messages.0.role', 'input.messages.0.content', 'input.messages.1', 'input.max_tokens', 'input.temperature'] as $field) {
            $this->assertArrayHasKey($field, $errors, "{$field} should be reported");
        }
    }

    public function test_messages_are_required_and_bounded(): void
    {
        $this->assertArrayHasKey('input.messages', $this->errorsFor($this->generateRequest(['mode' => 'completion'])));
        $this->assertArrayHasKey('input.messages', $this->errorsFor($this->generateRequest(['mode' => 'completion', 'messages' => []])));

        $nine = array_fill(0, 9, ['role' => 'user', 'content' => 'x']);
        $this->assertArrayHasKey('input.messages', $this->errorsFor($this->generateRequest(['mode' => 'completion', 'messages' => $nine])));
    }

    public function test_the_capability_must_be_a_real_ai_capability_and_the_product_module_is_not_one(): void
    {
        $errors = $this->errorsFor($this->generateRequest(['mode' => 'completion', 'messages' => $this->goodMessages(), 'capability' => 'fees']));
        $this->assertArrayHasKey('input.capability', $errors, 'a product module is not an AI capability');

        // A product module in the envelope is normal: it is not validated against the capability list.
        $errors = $this->errorsFor($this->generateRequest(['mode' => 'completion', 'messages' => []], 'fees'));
        $this->assertArrayNotHasKey('module', $errors);
        $this->assertArrayHasKey('input.messages', $errors);
    }

    public function test_the_controller_fails_closed_if_the_gateway_context_is_missing(): void
    {
        $this->expectException(GatewayException::class);

        $this->generator()->generate(Request::create('/api/intelligence/v1/generate', 'POST'));
    }

    // ---- models ------------------------------------------------------------

    private function models(): ModelsController
    {
        return new ModelsController($this->bare(ModelCatalog::class), $this->bare(ProviderCompatibility::class), new AiModuleRegistry(), $this->tasks());
    }

    private function modelsRequest(array $query): Request
    {
        $request = Request::create('/api/intelligence/v1/models', 'GET', $query);
        $request->attributes->set('intelligence.tenant', 41);
        $request->attributes->set('intelligence.trace_id', 'trace-models-001');

        return $request;
    }

    public function test_an_unknown_capability_is_refused(): void
    {
        try {
            $this->models()->index($this->modelsRequest(['capability' => 'nope']));
            $this->fail('Should have been refused.');
        } catch (GatewayException $e) {
            $this->assertSame('validation_failed', $e->errorCode);
            $this->assertArrayHasKey('capability', $e->errors);
        }
    }

    public function test_an_unknown_task_type_is_refused_and_the_known_ones_are_listed_rather_than_guessed(): void
    {
        foreach (['nonsense_task', ['generate_text'], 'Generate_Text'] as $bad) {
            try {
                $this->models()->index($this->modelsRequest(['task_type' => $bad]));
                $this->fail('Should have been refused.');
            } catch (GatewayException $e) {
                $this->assertSame('validation_failed', $e->errorCode);
                $this->assertStringContainsString('generate_questions', $e->errors['task_type'][0]);
            }
        }
    }

    public function test_a_known_task_type_resolves_to_its_capability_and_an_explicit_capability_wins(): void
    {
        $models = $this->models();

        $this->assertNull($models->resolveCapability(null, null));
        $this->assertSame('assessment_ai', $models->resolveCapability(null, 'generate_questions'));
        $this->assertSame('recruitment_ai', $models->resolveCapability('recruitment_ai', 'generate_questions'), 'the caller can always override the table');

        $this->expectException(GatewayException::class);
        $models->resolveCapability('fees', 'generate_questions'); // a product module is not a capability, even with a valid task
    }

    public function test_the_default_capability_exists_in_the_registry(): void
    {
        // GenerateController falls back to this when a caller names none; a rename would break every such call.
        $this->assertTrue((new AiModuleRegistry())->exists('generative_ai'));
    }
}
