<?php

namespace Tests\Feature\Security;

use App\Domain\K12\TeacherClassScopeService;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression coverage for finding K-01: the decentralized Knowledge Graph
 * read path (`App\Domain\Ontology\EntityResolver` / `App\Domain\KnowledgeGraph\GraphQueryService`,
 * reached through `OntologyController`, `/api/ai/ontology/*` and
 * `/api/ai/knowledge-graph/query`) previously had no equivalent of
 * `GraphBrowserController::restrictedStudentIds()` at all — a staff JWT that
 * passed the tenant gate could resolve/traverse ANY student in the institute
 * through this path, while the identical data via the centralized path
 * (`GraphBrowserTeacherScopingTest`, this same directory) was correctly
 * narrowed to the teacher's own classes.
 *
 * Unlike the centralized browser, nothing here needs to be mocked:
 * `EntityResolver::resolve()` and `GraphQueryService` are plain SQL against
 * `tblstudent`/`tblstudent_enrollment`, and `student` is a real, already-seeded
 * ontology entity (see `database/migrations/2026_08_20_000007_seed_core_ontology.php`),
 * so the full stack — `McpAuth` -> `McpContextHydrator` -> `McpContextResolver`
 * (building `McpRequestContext::$restrictedStudentIds`) -> `OntologyController`
 * -> `EntityResolver::applyTenantScope()`'s new restriction — is exercised
 * end to end against real fixture rows, the same harness pattern
 * `GraphBrowserTeacherScopingTest` uses.
 */
class OntologyResolverTeacherScopingTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    private int $syear;

    private int $standardId;

    private int $divisionId;

    /** @var int[] */
    private array $assignedStudentIds = [];

    /** The OTHER student in the same institute, outside this teacher's classes. */
    private int $unassignedStudentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Ontology Resolver Scoping Test School',
            'ShortCode' => 'ORS' . random_int(1000, 9999),
            'ContactPerson' => 'Test Contact',
            'Mobile' => '9999999999',
            'Email' => 'test@example.com',
            'ReceiptHeader' => 'Test',
            'ReceiptAddress' => 'Test',
            'FeeEmail' => 'test@example.com',
            'ReceiptContact' => '9999999999',
            'SortOrder' => '1',
            'Logo' => '',
            'created_at' => now(),
        ]);

        $this->syear = 2026;
        $this->standardId = random_int(100000, 199999);
        $this->divisionId = random_int(200000, 299999);

        foreach (range(1, 3) as $i) {
            $studentId = (int) DB::table('tblstudent')->insertGetId([
                'first_name' => "OntologyScopedStudent{$i}",
                'last_name' => 'Test',
                'sub_institute_id' => $this->subInstituteId,
                'file_size' => '',
                'file_type' => '',
            ]);

            DB::table('tblstudent_enrollment')->insert([
                'syear' => $this->syear,
                'student_id' => $studentId,
                'standard_id' => $this->standardId,
                'section_id' => $this->divisionId,
                'sub_institute_id' => $this->subInstituteId,
            ]);

            $this->assignedStudentIds[] = $studentId;
        }

        // A student in the SAME institute but a DIFFERENT class — proves the
        // restriction narrows below "whole institute", not just "whole class".
        $this->unassignedStudentId = (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'OntologyUnassignedStudent',
            'last_name' => 'Test',
            'sub_institute_id' => $this->subInstituteId,
            'file_size' => '',
            'file_type' => '',
        ]);

        DB::table('tblstudent_enrollment')->insert([
            'syear' => $this->syear,
            'student_id' => $this->unassignedStudentId,
            'standard_id' => $this->standardId + 1,
            'section_id' => $this->divisionId + 1,
            'sub_institute_id' => $this->subInstituteId,
        ]);
    }

    private function teacherToken(int $teacherId): string
    {
        return JWT::encode([
            'id' => $teacherId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 0,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
    }

    private function adminToken(int $adminId): string
    {
        return JWT::encode([
            'id' => $adminId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 1,
            'is_student' => false,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
    }

    private function assignTeacherToClass(int $teacherId): void
    {
        DB::table('class_teacher')->insert([
            'syear' => $this->syear,
            'sub_institute_id' => $this->subInstituteId,
            'grade_id' => 1,
            'standard_id' => $this->standardId,
            'division_id' => $this->divisionId,
            'teacher_id' => $teacherId,
            'created_at' => now(),
        ]);
    }

    private function resolveStudents(string $bearerToken): array
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $bearerToken])
            ->postJson('/api/ai/ontology/resolve', [
                'entity' => 'student',
                'limit' => 50,
            ])
            ->assertStatus(200);

        return array_map(
            fn (array $row) => (int) $row['id'],
            $response->json('data.results') ?? []
        );
    }

    public function test_admin_can_resolve_every_student_in_the_institute(): void
    {
        $adminId = random_int(600000, 699999);

        $ids = $this->resolveStudents($this->adminToken($adminId));
        sort($ids);

        $expected = array_merge($this->assignedStudentIds, [$this->unassignedStudentId]);
        sort($expected);

        $this->assertSame($expected, $ids, 'An administrator must remain unrestricted over the decentralized ontology path.');
    }

    public function test_assigned_teacher_resolves_only_their_own_students(): void
    {
        $teacherId = random_int(300000, 399999);
        $this->assignTeacherToClass($teacherId);

        $ids = $this->resolveStudents($this->teacherToken($teacherId));
        sort($ids);

        $expected = $this->assignedStudentIds;
        sort($expected);

        $this->assertSame($expected, $ids, 'A teacher queried the decentralized path and reached a student outside their assigned classes (K-01).');
        $this->assertNotContains(
            $this->unassignedStudentId,
            $ids,
            'A teacher queried the decentralized path and reached a same-institute student outside their own class.'
        );
    }

    public function test_unassigned_teacher_resolves_no_students_not_the_whole_institute(): void
    {
        $teacherId = random_int(500000, 599999);

        $ids = $this->resolveStudents($this->teacherToken($teacherId));

        $this->assertSame(
            [],
            $ids,
            'A teacher with no assigned classes must resolve zero students via the decentralized path, not the whole institute.'
        );
    }

    /**
     * Same real-row assertion `GraphBrowserTeacherScopingTest` makes for the
     * centralized path's underlying service — confirms
     * `McpContextResolver::resolve()` (the new construction site this fix
     * adds) feeds `EntityResolver` the identical restricted-id set
     * `TeacherClassScopeService` itself computes, not an approximation of it.
     */
    public function test_allowed_student_ids_matches_what_the_decentralized_path_actually_returned(): void
    {
        $teacherId = random_int(300000, 399999);
        $this->assignTeacherToClass($teacherId);

        $service = $this->app->make(TeacherClassScopeService::class);
        $direct = $service->allowedStudentIds($teacherId, $this->subInstituteId);
        sort($direct);

        $viaHttp = $this->resolveStudents($this->teacherToken($teacherId));
        sort($viaHttp);

        $this->assertSame($direct, $viaHttp);
    }
}
