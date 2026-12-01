<?php

namespace App\Services\PAL\ContextGraph;

use App\Domain\KnowledgeGraph\People\PeopleGraphService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Teacher Context — the staff-grain sibling of LearnerContextGraphService /
 * CourseContextService / AssessmentContextService.
 *
 * Identity comes from `tbluser` (SQL, always available). Organization/
 * relationships come from the live Neo4j staff graph (`PeopleGraphService`)
 * where reachable, wrapped in try/catch exactly like `LearnerContextGraphService`
 * wraps `CoherenceMapRepository` — a Neo4j outage degrades this layer rather
 * than failing the whole response. History reads `ai_evidence`/`ai_signals`
 * filtered on `subject_entity_key='teacher'`.
 *
 * There is no teacher analogue of a learner's "learning activities" or
 * "next best action" layer today — no agent raises a teacher-scoped signal
 * yet — so this class has 3 layers (identity, organization, history), not 4.
 * Omitted rather than faked with an empty placeholder.
 */
class TeacherContextService
{
    public function __construct(private readonly PeopleGraphService $people)
    {
    }

    public function build(int $staffId, ?int $tenantId = null): array
    {
        $staff = DB::table('tbluser')
            ->where('id', $staffId)
            ->when($tenantId, fn ($q) => $q->where('sub_institute_id', $tenantId))
            ->first(['id', 'first_name', 'middle_name', 'last_name', 'email', 'mobile', 'department_id', 'jobtitle_id', 'status', 'sub_institute_id']);

        if ($staff === null) {
            return [
                'available' => false,
                'message' => "Staff {$staffId} could not be resolved.",
            ];
        }

        $subInstituteId = (int) $staff->sub_institute_id;
        $name = trim(implode(' ', array_filter([$staff->first_name, $staff->middle_name, $staff->last_name])));

        return [
            'available' => true,
            'staff_id' => (int) $staff->id,
            'user_context' => [
                'name' => $name,
                'email' => $staff->email,
                'mobile' => $staff->mobile,
                'department_id' => $staff->department_id === null ? null : (int) $staff->department_id,
                'status' => $staff->status,
                'sub_institute_id' => $subInstituteId,
            ],
            'organization' => $this->resolveOrganization($staffId, $subInstituteId),
            'historical_context' => $this->resolveHistoricalContext($staffId, $subInstituteId),
            'assembled_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array{available: bool, roles: array<int, string>, class_teacher_of: int, teaches_class: int, class_teacher_links: array}
     */
    private function resolveOrganization(int $staffId, int $subInstituteId): array
    {
        $default = [
            'available' => false,
            'roles' => [],
            'class_teacher_of' => 0,
            'teaches_class' => 0,
            'class_teacher_links' => [],
        ];

        try {
            $facts = $this->people->staffMap($subInstituteId)[$staffId] ?? null;

            if ($facts === null) {
                return $default;
            }

            $roleNames = $this->people->roles($subInstituteId);

            $links = array_values(array_filter(
                $this->people->classTeacherLinks($subInstituteId, null),
                static fn (array $link) => $link['staff_id'] === $staffId
            ));

            return [
                'available' => true,
                'roles' => array_values(array_filter(array_map(
                    static fn (int $roleId) => $roleNames[$roleId] ?? null,
                    $facts['role_ids']
                ))),
                'class_teacher_of' => $facts['class_teacher_of'],
                'teaches_class' => $facts['teaches_class'],
                'class_teacher_links' => $links,
            ];
        } catch (Throwable) {
            return $default;
        }
    }

    /**
     * @return array{recent_evidence: array, recent_signals: array}
     */
    private function resolveHistoricalContext(int $staffId, int $subInstituteId): array
    {
        $evidence = [];

        if (Schema::hasTable('ai_evidence')) {
            $evidence = DB::table('ai_evidence')
                ->where('subject_entity_key', 'teacher')
                ->where('subject_id', $staffId)
                ->where('sub_institute_id', $subInstituteId)
                ->orderByDesc('id')
                ->limit(10)
                ->get(['id', 'kind', 'summary', 'observed_at', 'verified'])
                ->map(fn ($row) => (array) $row)
                ->all();
        }

        $signals = [];

        if (Schema::hasTable('ai_signals')) {
            $signals = DB::table('ai_signals')
                ->where('subject_entity_key', 'teacher')
                ->where('subject_id', $staffId)
                ->where('sub_institute_id', $subInstituteId)
                ->orderByDesc('detected_at')
                ->limit(10)
                ->get(['id', 'signal_key', 'severity', 'status', 'detected_at'])
                ->map(fn ($row) => (array) $row)
                ->all();
        }

        return [
            'recent_evidence' => $evidence,
            'recent_signals' => $signals,
        ];
    }
}
