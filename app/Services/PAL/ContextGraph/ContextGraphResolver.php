<?php

namespace App\Services\PAL\ContextGraph;

/**
 * The single entry point for "give me this subject's context" — dispatches
 * to whichever per-grain context service already answers that question,
 * rather than being a new context implementation itself.
 *
 * `LearnerContextGraphService`, `AssessmentContextService`,
 * `CurriculumContextService` and `TeacherContextService` each own one entity
 * grain already; this class exists so a caller (chiefly
 * `AgentContext::contextFor()`) doesn't need to know which one to call for a
 * given `subject_entity_key`.
 */
class ContextGraphResolver
{
    public function __construct(
        private readonly LearnerContextGraphService $learner,
        private readonly AssessmentContextService $assessment,
        private readonly CurriculumContextService $curriculum,
        private readonly TeacherContextService $teacher,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forSubject(string $entityKey, int|string $id, ?int $tenantId = null): array
    {
        return match ($entityKey) {
            'student' => $this->learner->build((int) $id, null, $tenantId),
            'curriculum' => $this->curriculum->build((int) $id, $tenantId),
            'question_paper', 'assessment' => $this->assessment->build((int) $id, $tenantId),
            'teacher', 'staff' => $this->teacher->build((int) $id, $tenantId),
            default => [
                'available' => false,
                'message' => sprintf('No context assembler registered for entity "%s".', $entityKey),
            ],
        };
    }
}
