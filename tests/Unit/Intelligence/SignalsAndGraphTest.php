<?php

namespace Tests\Unit\Intelligence;

use App\Domain\AI\Signals\SignalStore;
use App\Domain\Intelligence\Gateway\Envelope;
use App\Domain\Intelligence\Gateway\GatewayException;
use App\Domain\Intelligence\Read\ReadInputRules;
use App\Domain\KnowledgeGraph\GraphQueryService;
use App\Domain\KnowledgeGraph\TraversalSpec;
use App\Http\Controllers\Intelligence\GraphQueryController;
use App\Http\Controllers\Intelligence\SignalsController;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * POST /v1/signals against the REAL SignalStore and POST /v1/graph/query against a stand-in for GraphQueryService
 * (its own tenant and scope rules are the engine's, and are not re-tested here), over a throwaway in-memory SQLite
 * database. What is proved is the gateway's part: who may ask, what is accepted, what is passed to the engine, and
 * what is, and is not, handed back.
 */
class SignalsAndGraphTest extends TestCase
{
    use GatewayHarness;

    private const T = 41;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness();

        (require dirname(__DIR__, 3) . '/database/migrations/2026_08_20_000003_create_ai_intelligence_tables.php')->up();
    }

    // ---- fixtures ----------------------------------------------------------

    private function scope(string $role = 'staff', bool $student = false, int $tenant = self::T): McpRequestContext
    {
        return new McpRequestContext(7, $role, $tenant, [$tenant], null, 5, null, null, false, $student);
    }

    /** @param array<string, mixed> $input */
    private function request(array $input, ?McpRequestContext $scope = null, string $userRole = 'staff', array $options = []): Request
    {
        $request = Request::create('/api/intelligence/v1/signals', 'POST');
        $request->attributes->set('intelligence.envelope', new Envelope(
            (string) self::T, 'k12', 'fees',
            ['user_id' => '1', 'role' => $userRole, 'locale' => null, 'academic_year' => null, 'term_id' => null],
            'read_signals', 'trace-read-0001', $options + ['async' => false, 'include_sources' => false, 'language' => null], $input
        ));
        $request->attributes->set('intelligence.tenant', self::T);
        $request->attributes->set('mcp_context', $scope ?? $this->scope());

        return $request;
    }

    private function signal(array $overrides = []): int
    {
        return (int) DB::table('ai_signals')->insertGetId($overrides + [
            'signal_key' => 'fees.collection_risk', 'domain' => 'k12', 'subject_entity_key' => 'student', 'subject_id' => 88231,
            'subject_label' => 'Asha Patel', 'score' => 0.82, 'severity' => 'high', 'confidence' => 0.7,
            'components' => json_encode(['overdue_days' => 'INTERNAL-COMPONENT']), 'context' => json_encode(['note' => 'INTERNAL-CONTEXT']),
            'status' => 'open', 'detected_at' => '2026-12-01 10:00:00', 'sub_institute_id' => self::T,
        ]);
    }

    private function signalsController(): SignalsController
    {
        $store = (new ReflectionClass(SignalStore::class))->newInstanceWithoutConstructor();

        return new SignalsController($store, new ReadInputRules());
    }

    /** @return array<string, mixed> */
    private function signals(array $input, ?McpRequestContext $scope = null, array $options = []): array
    {
        $response = $this->signalsController()->signals($this->request($input, $scope, 'staff', $options));
        $this->assertSame(200, $response->getStatusCode());

        return json_decode($response->getContent(), true);
    }

    private function refusal(callable $call): GatewayException
    {
        try {
            $call();
        } catch (GatewayException $e) {
            return $e;
        }

        $this->fail('The call should have been refused.');
    }

    // ---- signals -----------------------------------------------------------

    public function test_it_lists_this_tenants_open_signals_only(): void
    {
        $mine = $this->signal();
        $this->signal(['sub_institute_id' => 99, 'subject_id' => 1]);
        $this->signal(['status' => 'resolved', 'subject_id' => 2]);
        $this->signal(['status' => 'cased', 'subject_id' => 3]);

        $body = $this->signals([]);

        $this->assertSame(['signal:' . $mine], array_column($body['data']['result']['signals'], 'id'));
        $this->assertSame(1, $body['data']['result']['count']);
        $this->assertFalse($body['data']['result']['has_more']);
        $this->assertSame('trace-read-0001', $body['trace_id']);
        $this->assertNull($body['data']['model_used']);
        $this->assertFalse($body['data']['requires_approval']);
    }

    public function test_it_returns_the_documented_fields_and_none_of_the_detectors_internals(): void
    {
        $this->signal();

        $row = $this->signals([])['data']['result']['signals'][0];

        $this->assertSame([
            'id' => 'signal:1', 'signal_key' => 'fees.collection_risk',
            'subject' => ['entity' => 'student', 'id' => '88231', 'label' => 'Asha Patel'],
            'severity' => 'high', 'score' => 0.82, 'confidence' => 0.7, 'status' => 'open', 'detected_at' => '2026-12-01 10:00:00',
        ], $row);
        $this->assertStringNotContainsString('INTERNAL', json_encode($row));
    }

    public function test_the_severity_filter_is_a_floor_and_a_made_up_severity_is_refused_not_ignored(): void
    {
        foreach (['low', 'moderate', 'high', 'critical'] as $i => $severity) {
            $this->signal(['severity' => $severity, 'subject_id' => 100 + $i]);
        }

        $this->assertSame(['critical', 'high'], array_column($this->signals(['min_severity' => 'high'])['data']['result']['signals'], 'severity'));

        // The engine would answer an unknown severity with EVERY severity; the gateway must not let that through.
        $e = $this->refusal(fn () => $this->signals(['min_severity' => 'urgent']));
        $this->assertSame(422, $e->status);
        $this->assertArrayHasKey('input.min_severity', $e->errors);
    }

    public function test_a_subject_filter_needs_both_entity_and_id_and_matches_both(): void
    {
        $this->signal(['subject_id' => 5]);
        $this->signal(['subject_entity_key' => 'employee', 'subject_id' => 5, 'subject_label' => 'An employee']);
        $this->signal(['subject_id' => 6]);

        $body = $this->signals(['subject' => ['entity' => 'student', 'id' => '5']]);

        $this->assertCount(1, $body['data']['result']['signals']);
        $this->assertSame(['entity' => 'student', 'id' => '5', 'label' => 'Asha Patel'], $body['data']['result']['signals'][0]['subject']);

        foreach ([['entity' => 'student'], ['id' => 5], ['entity' => 'student', 'id' => 'abc'], ['entity' => 'student', 'id' => 5, 'extra' => 1], 'student:5'] as $bad) {
            $this->assertSame(422, $this->refusal(fn () => $this->signals(['subject' => $bad]))->status, json_encode($bad));
        }
    }

    public function test_the_signal_key_filter_and_the_limit_with_a_has_more_flag(): void
    {
        $this->signal(['signal_key' => 'attendance.drop', 'subject_id' => 1]);
        foreach ([2, 3, 4] as $id) {
            $this->signal(['subject_id' => $id]);
        }

        $this->assertCount(1, $this->signals(['signal_key' => 'attendance.drop'])['data']['result']['signals']);

        $page = $this->signals(['limit' => 3])['data']['result'];
        $this->assertCount(3, $page['signals']);
        $this->assertTrue($page['has_more']);

        $all = $this->signals(['limit' => 4])['data']['result'];
        $this->assertCount(4, $all['signals']);
        $this->assertFalse($all['has_more']);

        foreach ([0, 201, '5', 1.5] as $limit) {
            $this->assertSame(422, $this->refusal(fn () => $this->signals(['limit' => $limit]))->status, json_encode($limit));
        }
    }

    public function test_sources_are_listed_only_when_asked_for(): void
    {
        $id = $this->signal();

        $this->assertSame([], $this->signals([])['data']['sources']);
        $this->assertSame([['type' => 'signal', 'ref' => 'signal:' . $id, 'label' => 'fees.collection_risk', 'score' => 0.7]], $this->signals([], null, ['include_sources' => true])['data']['sources']);
    }

    public function test_no_signals_is_an_empty_list_not_an_error(): void
    {
        $body = $this->signals([]);

        $this->assertTrue($body['success']);
        $this->assertSame('No open signals.', $body['message']);
        $this->assertSame([], $body['data']['result']['signals']);
    }

    public function test_unknown_input_fields_and_async_are_refused(): void
    {
        $e = $this->refusal(fn () => $this->signals(['signal_key' => 'fees.collection_risk', 'where' => '1=1', 'tenant_id' => 99]));
        $this->assertSame(422, $e->status);
        $this->assertStringContainsString('where', $e->errors['input'][0]);

        $this->assertSame(422, $this->refusal(fn () => $this->signals([], null, ['async' => true]))->status);
        $this->assertSame(422, $this->refusal(fn () => $this->signals(['signal_key' => 'Bad Key']))->status);
    }

    public function test_a_student_is_refused_however_the_student_is_identified(): void
    {
        $this->signal();

        $byRole = $this->scope('student');
        $byFlag = $this->scope('staff', true);
        foreach ([[$byRole, 'staff'], [$byFlag, 'staff'], [$this->scope(), 'student']] as [$scope, $declared]) {
            $e = $this->refusal(fn () => $this->signalsController()->signals($this->request([], $scope, $declared)));
            $this->assertSame(403, $e->status);
            $this->assertSame('Signals are not available to student accounts.', $e->getMessage());
        }
    }

    public function test_a_scope_for_another_tenant_is_never_used(): void
    {
        $this->signal();

        $e = $this->refusal(fn () => $this->signalsController()->signals($this->request([], $this->scope('staff', false, 42))));

        $this->assertSame(500, $e->status);
        $this->assertSame('internal_error', $e->errorCode);
    }

    public function test_an_engine_failure_is_a_safe_502(): void
    {
        $store = $this->createMock(SignalStore::class);
        $store->method('open')->willThrowException(new RuntimeException('SQLSTATE[42S02] table db-internal-7.ai_signals missing'));
        $controller = new SignalsController($store, new ReadInputRules());

        $e = $this->refusal(fn () => $controller->signals($this->request([])));

        $this->assertSame(502, $e->status);
        $this->assertStringNotContainsString('db-internal', $e->getMessage());
        $this->assertCount(1, $this->reported);
    }

    // ---- graph -------------------------------------------------------------

    /** @var array<int, array{0: TraversalSpec, 1: McpRequestContext}> */
    private array $traversals = [];

    /** @param array<string, mixed> $walk */
    private function graphController(array $walk): GraphQueryController
    {
        $this->traversals = [];
        $service = $this->createMock(GraphQueryService::class);
        $service->method('traverse')->willReturnCallback(function (TraversalSpec $spec, McpRequestContext $scope) use ($walk): array {
            $this->traversals[] = [$spec, $scope];

            return $walk;
        });

        return new GraphQueryController($service, new ReadInputRules());
    }

    private function walk(): array
    {
        return [
            'start' => ['entity' => 'student', 'id' => 88231, 'label' => 'Asha Patel', 'attributes' => ['grade' => '7'], 'via' => null, 'depth' => 0, 'source' => 'sql'],
            'nodes' => [
                ['entity' => 'student', 'id' => 88231, 'label' => 'Asha Patel', 'attributes' => ['grade' => '7'], 'via' => null, 'depth' => 0, 'source' => 'sql'],
                ['entity' => 'assessment', 'id' => 9, 'label' => 'Term 1 maths', 'attributes' => [], 'via' => 'TOOK', 'depth' => 1, 'source' => 'graph'],
            ],
            'edges' => [['from' => 'student:88231', 'to' => 'assessment:9', 'relation' => 'TOOK', 'relationship_key' => 'INTERNAL-REL-KEY', 'source' => 'graph']],
            'truncated' => false,
            'sources' => ['sql' => 1, 'graph' => 1],
        ];
    }

    /** @param array<string, mixed> $input */
    private function graph(array $input, ?array $walk = null, ?McpRequestContext $scope = null, array $options = []): array
    {
        $response = $this->graphController($walk ?? $this->walk())->query($this->request($input, $scope, 'staff', $options));
        $this->assertSame(200, $response->getStatusCode());
        $this->raw = (string) $response->getContent();

        return json_decode($response->getContent(), true);
    }

    private string $raw = '';

    public function test_a_walk_is_bounded_by_the_engines_own_spec_and_the_gateways_defaults(): void
    {
        $this->graph(['entity' => 'student', 'id' => '88231']);

        [$spec, $scope] = $this->traversals[0];
        $this->assertSame('student', $spec->startEntityKey);
        $this->assertSame(88231, $spec->startId);
        $this->assertSame(2, $spec->maxDepth);
        $this->assertSame(50, $spec->limitPerHop);
        $this->assertSame([], $spec->path);
        $this->assertSame(self::T, $scope->selectedInstituteId);
    }

    public function test_path_relations_depth_and_limit_reach_the_engine(): void
    {
        $this->graph(['entity' => 'student', 'id' => 'ABC-1', 'path' => ['assessment', 'exam_paper'], 'relations' => ['TOOK', 'USES'], 'max_depth' => 3, 'limit' => 10]);

        [$spec] = $this->traversals[0];
        $this->assertSame('ABC-1', $spec->startId);
        $this->assertSame(['assessment', 'exam_paper'], $spec->path);
        $this->assertSame(['TOOK', 'USES'], $spec->relations);
        $this->assertSame(3, $spec->maxDepth);
        $this->assertSame(10, $spec->limitPerHop);
    }

    public function test_the_result_names_nodes_and_edges_and_hides_the_stores_and_edge_keys(): void
    {
        $body = $this->graph(['entity' => 'student', 'id' => '88231'], null, null, ['include_sources' => true]);
        $result = $body['data']['result'];

        $this->assertTrue($result['found']);
        $this->assertSame(['entity' => 'student', 'id' => '88231', 'label' => 'Asha Patel', 'attributes' => ['grade' => '7'], 'via' => null, 'depth' => 0], $result['start']);
        $this->assertSame([['from' => 'student:88231', 'to' => 'assessment:9', 'relation' => 'TOOK']], $result['edges']);
        $this->assertFalse($result['truncated']);
        $this->assertSame([['type' => 'graph_node', 'ref' => 'student:88231', 'label' => 'Asha Patel'], ['type' => 'graph_node', 'ref' => 'assessment:9', 'label' => 'Term 1 maths']], $body['data']['sources']);
        $this->assertStringNotContainsString('INTERNAL-REL-KEY', json_encode($body));
        $this->assertStringNotContainsString('"source"', json_encode($body));
        $this->assertNull($body['data']['model_used']);
        // An empty attribute set is an object, not a list.
        $this->assertStringContainsString('"attributes":{}', $this->raw);
    }

    public function test_a_start_the_engine_cannot_find_is_found_false_not_an_error(): void
    {
        $empty = ['start' => null, 'nodes' => [], 'edges' => [], 'truncated' => false, 'sources' => ['sql' => 0, 'graph' => 0]];

        $body = $this->graph(['entity' => 'student', 'id' => '1'], $empty);

        $this->assertTrue($body['success']);
        $this->assertFalse($body['data']['result']['found']);
        $this->assertNull($body['data']['result']['start']);
        $this->assertSame('No matching record in scope.', $body['message']);
    }

    public function test_graph_input_that_is_not_a_bounded_named_walk_is_refused_before_the_engine(): void
    {
        foreach ([
            [],
            ['entity' => 'student'],
            ['id' => '1'],
            ['entity' => 'Student', 'id' => '1'],
            ['entity' => 'student', 'id' => '1; MATCH (n) DETACH DELETE n'],
            ['entity' => 'student', 'id' => '1', 'cypher' => 'MATCH (n) RETURN n'],
            ['entity' => 'student', 'id' => '1', 'max_depth' => 7],
            ['entity' => 'student', 'id' => '1', 'max_depth' => 0],
            ['entity' => 'student', 'id' => '1', 'limit' => 201],
            ['entity' => 'student', 'id' => '1', 'path' => ['a', 'b', 'c', 'd', 'e', 'f', 'g']],
            ['entity' => 'student', 'id' => '1', 'path' => ['assessment'], 'relations' => ['TOOK', 'USES']],
            ['entity' => 'student', 'id' => '1', 'path' => 'assessment'],
            ['entity' => 'student', 'id' => '1', 'relations' => ['TOOK) DETACH DELETE (n']],
        ] as $input) {
            $e = $this->refusal(fn () => $this->graph($input));
            $this->assertSame(422, $e->status, json_encode($input));
        }

        $this->assertSame([], $this->traversals, 'the engine was never reached');
    }

    public function test_graph_is_refused_to_students_and_async_and_a_foreign_scope(): void
    {
        $controller = $this->graphController($this->walk());

        $e = $this->refusal(fn () => $controller->query($this->request(['entity' => 'student', 'id' => '1'], $this->scope('student'))));
        $this->assertSame(403, $e->status);
        $this->assertSame('Graph queries are not available to student accounts.', $e->getMessage());

        $this->assertSame(422, $this->refusal(fn () => $controller->query($this->request(['entity' => 'student', 'id' => '1'], null, 'staff', ['async' => true])))->status);
        $this->assertSame(500, $this->refusal(fn () => $controller->query($this->request(['entity' => 'student', 'id' => '1'], $this->scope('staff', false, 42))))->status);
        $this->assertSame([], $this->traversals);
    }

    public function test_a_graph_engine_failure_is_a_safe_502(): void
    {
        $service = $this->createMock(GraphQueryService::class);
        $service->method('traverse')->willThrowException(new RuntimeException('bolt://db-internal-7:7687 connection refused'));
        $controller = new GraphQueryController($service, new ReadInputRules());

        $e = $this->refusal(fn () => $controller->query($this->request(['entity' => 'student', 'id' => '1'])));

        $this->assertSame(502, $e->status);
        $this->assertStringNotContainsString('db-internal', $e->getMessage());
    }
}
