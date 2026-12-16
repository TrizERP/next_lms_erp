<?php

namespace Tests\Feature\SharedContext;

use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/pal/shared-context/{entityType?}/{entityId?} -- K-12's
 * ContextAssemblyContract implementation (ContextAssembler), per
 * docs/context-graph/CONTEXT_LAYER_DESIGN.md §5/§8.
 *
 * Seeding/token pattern copied directly from
 * tests/Feature/Pal/ContextGraphControllerTest.php -- the house convention
 * for this route group (DatabaseTransactions + hand-built JWTs, no
 * auth-mocking helper) -- since this endpoint re-checks the exact same
 * self/teacher-class-scope authorization PalApiAuth/ContextGraphController
 * already enforce for {learnerId}-shaped routes, just inside
 * ContextAssembler instead (this route's params aren't named `learnerId`,
 * so PalApiAuth's own scoping never fires for it).
 */
class K12ContextAssemblerTest extends TestCase
{
    use DatabaseTransactions;

    private int $subInstituteId;

    private int $syear;

    private int $standardId;

    private int $divisionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subInstituteId = (int) DB::table('school_setup')->insertGetId([
            'SchoolName' => 'Shared Context Test School',
            'ShortCode' => 'SCT' . random_int(1000, 9999),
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

        DB::table('standard')->insert([
            'id' => $this->standardId,
            'name' => 'Shared Context Test Standard',
            'sub_institute_id' => $this->subInstituteId,
        ]);

        DB::table('division')->insert([
            'id' => $this->divisionId,
            'name' => 'Shared Context Test Division',
            'sub_institute_id' => $this->subInstituteId,
        ]);
    }

    private function createStudent(bool $withEnrollment = true): int
    {
        $studentId = (int) DB::table('tblstudent')->insertGetId([
            'first_name' => 'SharedContext',
            'last_name' => 'Student',
            'sub_institute_id' => $this->subInstituteId,
            'file_size' => '',
            'file_type' => '',
        ]);

        if ($withEnrollment) {
            DB::table('tblstudent_enrollment')->insert([
                'syear' => $this->syear,
                'student_id' => $studentId,
                'standard_id' => $this->standardId,
                'section_id' => $this->divisionId,
                'sub_institute_id' => $this->subInstituteId,
            ]);
        }

        return $studentId;
    }

    private function studentToken(int $studentId): string
    {
        return JWT::encode([
            'id' => $studentId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 0,
            'is_student' => true,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));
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

    public function test_student_can_view_own_shared_context(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.entity_type', 'student');
        $response->assertJsonPath('data.entity_id', $studentId);
        $response->assertJsonPath('data.access_control_result', 'granted:self');
        $response->assertJsonPath('data.role', 'student');
        $response->assertJsonPath('data.role_category', 'learner');
        $response->assertJsonPath('data.context_schema_version', 1);
        $response->assertJsonPath('data.knowledge_refs', []);
        $response->assertJsonStructure(['data' => [
            'tenant_id', 'user_id', 'session_id', 'task_id', 'intent_hint',
            'role', 'role_category', 'module', 'authorization_scope',
            'entity_type', 'entity_id', 'knowledge_refs', 'relevant_concepts',
            'prerequisites', 'situation', 'decision_id', 'decision_type',
            'evidence_refs', 'confidence', 'explanation', 'trace_id',
            'assembly_timestamp', 'access_control_result',
        ]]);
    }

    public function test_teacher_in_class_scope_can_view_students_shared_context(): void
    {
        $studentId = $this->createStudent();
        $teacherId = random_int(300000, 399999);

        DB::table('class_teacher')->insert([
            'syear' => $this->syear,
            'sub_institute_id' => $this->subInstituteId,
            'grade_id' => 1,
            'standard_id' => $this->standardId,
            'division_id' => $this->divisionId,
            'teacher_id' => $teacherId,
            'created_at' => now(),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->teacherToken($teacherId)])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.access_control_result', 'granted:teacher_scope');
        $response->assertJsonPath('data.role', 'staff');
        $response->assertJsonPath('data.role_category', 'staff');
    }

    public function test_admin_is_unrestricted_for_shared_context(): void
    {
        $studentId = $this->createStudent();
        $adminId = random_int(600000, 699999);

        // No class_teacher / timetable row for this admin at all.
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->adminToken($adminId)])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.access_control_result', 'granted:admin');
        $response->assertJsonPath('data.role', 'admin');
        $response->assertJsonPath('data.role_category', 'admin');
    }

    public function test_teacher_outside_class_scope_is_denied(): void
    {
        $studentId = $this->createStudent();
        $unassignedTeacherId = random_int(500000, 599999);

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->teacherToken($unassignedTeacherId)])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(403);
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('reason', 'unauthorized');
    }

    public function test_student_cannot_access_another_students_shared_context(): void
    {
        $ownStudentId = $this->createStudent();
        $otherStudentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($ownStudentId)])
            ->getJson("/api/pal/shared-context/student/{$otherStudentId}");

        $response->assertStatus(403);
        $response->assertJsonPath('reason', 'unauthorized');
    }

    public function test_unknown_student_id_short_circuits_to_not_found(): void
    {
        // Self-lookup for an id with no tblstudent row at all: the
        // self-check passes (same convention as PalApiAuth's own "unknown
        // learner id -- permit only self-lookups" branch), and the 404
        // comes from the resolver finding no such entity, not from
        // authorization -- same discipline as
        // ContextGraphControllerTest::test_unknown_student_id_short_circuits_without_exception.
        $unknownStudentId = 999999992;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($unknownStudentId)])
            ->getJson("/api/pal/shared-context/student/{$unknownStudentId}");

        $response->assertStatus(404);
        $response->assertJsonPath('reason', 'not_found');
    }

    public function test_staff_requesting_a_completely_unknown_student_gets_not_found_not_unauthorized(): void
    {
        // A staff/teacher caller (not self) for an id that resolves to no
        // tenant at all -- must land on not_found, not unauthorized, so a
        // caller cannot distinguish "exists elsewhere" from "exists but
        // denied" from the status code alone (same no-403-vs-404-leak rule
        // PalApiAuth/ContextGraphController already follow).
        $teacherId = random_int(300000, 399999);
        $unknownStudentId = 999999993;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->teacherToken($teacherId)])
            ->getJson("/api/pal/shared-context/student/{$unknownStudentId}");

        $response->assertStatus(404);
        $response->assertJsonPath('reason', 'not_found');
    }

    public function test_entity_type_without_entity_id_is_ambiguous_scope(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson('/api/pal/shared-context/student');

        $response->assertStatus(422);
        $response->assertJsonPath('reason', 'ambiguous_scope');
    }

    public function test_no_entity_or_task_returns_a_valid_sparse_context_object(): void
    {
        $studentId = $this->createStudent();

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $this->studentToken($studentId)])
            ->getJson('/api/pal/shared-context');

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.entity_type', null);
        $response->assertJsonPath('data.entity_id', null);
        $response->assertJsonPath('data.task_id', null);
        $response->assertJsonPath('data.decision_id', null);
        $response->assertJsonPath('data.knowledge_refs', []);
        $response->assertJsonPath('data.access_control_result', 'granted:no_entity_scope');
        $response->assertJsonPath('data.role', 'student');
        $response->assertJsonPath('data.role_category', 'learner');
        $response->assertJsonPath('data.user_id', $studentId);
        $response->assertJsonPath('data.tenant_id', $this->subInstituteId);
    }

    public function test_native_role_is_resolved_via_profile_name_when_available(): void
    {
        // pal_auth's own `role` is coarse (student/admin/staff only --
        // PalApiAuth). Where a richer profile exists, ContextAssembler
        // prefers it (via the same RoleWorkspaceApiController::roleKeyFor()
        // every role-dashboard screen already uses) so `role`/`role_category`
        // can distinguish a teacher from other non-admin staff.
        $studentId = $this->createStudent();
        $teacherId = random_int(300000, 399999);

        DB::table('class_teacher')->insert([
            'syear' => $this->syear,
            'sub_institute_id' => $this->subInstituteId,
            'grade_id' => 1,
            'standard_id' => $this->standardId,
            'division_id' => $this->divisionId,
            'teacher_id' => $teacherId,
            'created_at' => now(),
        ]);

        $profileId = (int) DB::table('tbluserprofilemaster')->insertGetId([
            'parent_id' => 0,
            'name' => 'Teacher',
            'description' => 'Teacher',
            'sort_order' => 1,
            'status' => 1,
            'sub_institute_id' => $this->subInstituteId,
            'client_id' => null,
        ]);

        $token = JWT::encode([
            'id' => $teacherId,
            'sub_institute_id' => $this->subInstituteId,
            'is_admin' => 0,
            'is_student' => false,
            'user_profile_id' => $profileId,
            'client_id' => null,
        ], env('JWT_SECRET'), env('JWT_ALGO', 'HS256'));

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson("/api/pal/shared-context/student/{$studentId}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.role', 'teacher');
        $response->assertJsonPath('data.role_category', 'educator');
    }
}
