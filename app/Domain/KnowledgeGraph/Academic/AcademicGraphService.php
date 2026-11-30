<?php

namespace App\Domain\KnowledgeGraph\Academic;

use App\Services\Neo4jService;

/**
 * Read-only Neo4j queries for the Timetable and Exam agent pipelines.
 *
 * It sits beside PeopleGraphService / ExamAssessmentGraphReasoningEngine and follows the same
 * rule: the institute is bound on EVERY node a query touches, so a traversal can never wander
 * into another institute's graph. Nothing here writes to Neo4j and nothing is invented: a
 * relationship that is not in the graph is simply absent from the result and the caller reports
 * it as missing.
 *
 * Relationships used (all already loaded by the Neo4j migration; verified against the live graph):
 *
 *   (Standard)-[:HAS_SUBJECT]->(Subject)        (Standard)-[:HAS_DIVISION]->(Division)
 *   (Division)-[:SCHEDULED]->(Subject)          (Staff)-[:CLASS_TEACHER_OF]->(Division)
 *   (Standard)-[:HAS_EXAMINATION]->(Examination)   (Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule)
 *   (Subject)-[:HAS_ASSESSMENT]->(Assessment)-[:HAS_QUESTION]->(Question)-[:ASSESSES]->(Concept)
 *   (Concept)-[:PREREQUISITE_OF]->(Concept)
 *
 * Honest limits the agents surface: the graph holds no room or period node, and there is no
 * Staff -> Subject TEACHES edge loaded for most institutes, so teacher-load and room conflicts
 * can only come from the SQL timetable.
 */
class AcademicGraphService
{
    public function __construct(private readonly Neo4jService $neo4j)
    {
    }

    /** Round-trip check. @return array{ok: bool, ms: int, error: ?string} */
    public function ping(): array
    {
        $t = microtime(true);
        try {
            $this->neo4j->run('RETURN 1 AS ok');

            return ['ok' => true, 'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'ms' => (int) round((microtime(true) - $t) * 1000), 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** Subjects the graph allocates to each standard. @return array<int, array<int, int>> standard_id => subject ids */
    public function standardSubjects(int $inst): array
    {
        return $this->pairs(
            'MATCH (s:Standard)-[:HAS_SUBJECT]->(b:Subject) WHERE s.sub_institute_id = $inst AND b.sub_institute_id = $inst
             RETURN DISTINCT s.stId AS a, b.subId AS b',
            ['inst' => $inst]
        );
    }

    /** Divisions the graph places under each standard. @return array<int, array<int, int>> standard_id => division ids */
    public function standardDivisions(int $inst): array
    {
        return $this->pairs(
            'MATCH (s:Standard)-[:HAS_DIVISION]->(d:Division) WHERE s.sub_institute_id = $inst AND d.sub_institute_id = $inst
             RETURN DISTINCT s.stId AS a, d.divisionId AS b',
            ['inst' => $inst]
        );
    }

    /** (Division)-[:SCHEDULED]->(Subject). @return array<int, array<int, int>> division_id => subject ids */
    public function scheduledSubjects(int $inst): array
    {
        return $this->pairs(
            'MATCH (d:Division)-[:SCHEDULED]->(b:Subject) WHERE d.sub_institute_id = $inst AND b.sub_institute_id = $inst
             RETURN DISTINCT d.divisionId AS a, b.subId AS b',
            ['inst' => $inst]
        );
    }

    /** Which of these user ids exist as Staff nodes. @param array<int,int> $ids @return array<int, int> */
    public function staffPresent(int $inst, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->rows(
            'MATCH (s:Staff) WHERE s.sub_institute_id = $inst AND s.staffId IN $ids RETURN DISTINCT s.staffId AS id',
            ['inst' => $inst, 'ids' => array_values(array_map('intval', $ids))]
        );

        return array_values(array_map(static fn ($r) => (int) $r['id'], $rows));
    }

    /** (Staff)-[:CLASS_TEACHER_OF]->(Division). @return array<int, array<int, int>> division_id => staff ids */
    public function classTeachers(int $inst): array
    {
        return $this->pairs(
            'MATCH (s:Staff)-[:CLASS_TEACHER_OF]->(d:Division) WHERE s.sub_institute_id = $inst AND d.sub_institute_id = $inst
             RETURN DISTINCT d.divisionId AS a, s.staffId AS b',
            ['inst' => $inst]
        );
    }

    /**
     * Examinations of one academic year as the graph holds them: examinationId => standard/subject/date.
     *
     * @return array<int, array{standard_id: ?int, subject_id: ?int, exam_date: ?string}>
     */
    public function examinations(int $inst, int $syear): array
    {
        $rows = $this->rows(
            'MATCH (s:Standard)-[:HAS_EXAMINATION]->(e:Examination)
             WHERE s.sub_institute_id = $inst AND e.sub_institute_id = $inst AND e.syear = $syear
             RETURN e.examinationId AS id, e.standard_id AS standard_id, e.subject_id AS subject_id, e.exam_date AS exam_date',
            ['inst' => $inst, 'syear' => $syear]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = [
                'standard_id' => $r['standard_id'] === null ? null : (int) $r['standard_id'],
                'subject_id' => $r['subject_id'] === null ? null : (int) $r['subject_id'],
                'exam_date' => $r['exam_date'] === null ? null : (string) $r['exam_date'],
            ];
        }

        return $out;
    }

    /**
     * Students the graph enrols in each standard for one academic year: (Student {syear})-[:ENROLLED_IN]->(Standard).
     * The graph holds one Student node per student per year, so the year is part of the question.
     *
     * @return array<int, int> standard_id => distinct students
     */
    public function studentsPerStandard(int $inst, int $syear): array
    {
        $rows = $this->rows(
            'MATCH (s:Student)-[:ENROLLED_IN]->(st:Standard)
             WHERE s.sub_institute_id = $inst AND st.sub_institute_id = $inst AND s.syear = $syear
             RETURN st.stId AS standard_id, count(DISTINCT s.student_id) AS students',
            ['inst' => $inst, 'syear' => $syear]
        );
        $out = [];
        foreach ($rows as $r) {
            if ($r['standard_id'] !== null) {
                $out[(int) $r['standard_id']] = (int) $r['students'];
            }
        }

        return $out;
    }

    /** Count of (Standard)-[:HAS_EXAM_SCHEDULE]->(ExamSchedule) nodes for the year. */
    public function examScheduleCount(int $inst, int $syear): int
    {
        $rows = $this->rows(
            'MATCH (s:Standard)-[:HAS_EXAM_SCHEDULE]->(e:ExamSchedule)
             WHERE s.sub_institute_id = $inst AND e.sub_institute_id = $inst AND e.syear = $syear RETURN count(e) AS c',
            ['inst' => $inst, 'syear' => $syear]
        );

        return (int) ($rows[0]['c'] ?? 0);
    }

    /**
     * What the graph knows about each question paper: its questions and the concepts they assess.
     *
     * @param  array<int, int>  $paperIds  question_paper ids
     * @return array<int, array{questions: int, concepts: int, concept_ids: array<int, int>}> paper id => counts
     */
    public function assessments(int $inst, array $paperIds): array
    {
        if ($paperIds === []) {
            return [];
        }
        $rows = $this->rows(
            'MATCH (a:Assessment) WHERE a.sub_institute_id = $inst AND a.assId IN $ids
             OPTIONAL MATCH (a)-[:HAS_QUESTION]->(q:Question) WHERE q.sub_institute_id = $inst
             OPTIONAL MATCH (q)-[:ASSESSES]->(c:Concept) WHERE c.sub_institute_id = $inst
             RETURN a.assId AS id, count(DISTINCT q) AS questions, count(DISTINCT c) AS concepts, collect(DISTINCT c.conceptId) AS concept_ids',
            ['inst' => $inst, 'ids' => array_values(array_map('intval', $paperIds))]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = [
                'questions' => (int) $r['questions'],
                'concepts' => (int) $r['concepts'],
                'concept_ids' => array_values(array_map('intval', array_filter((array) $r['concept_ids'], static fn ($v) => $v !== null))),
            ];
        }

        return $out;
    }

    /**
     * Concepts a set of question-bank questions assess.
     *
     * @param  array<int, int>  $questionIds
     * @return array<int, array<int, array{id: int, name: string}>> question id => concepts
     */
    public function questionConcepts(int $inst, array $questionIds): array
    {
        if ($questionIds === []) {
            return [];
        }
        $rows = $this->rows(
            'MATCH (q:Question)-[:ASSESSES]->(c:Concept) WHERE q.sub_institute_id = $inst AND c.sub_institute_id = $inst AND q.qId IN $ids
             RETURN q.qId AS q, c.conceptId AS id, c.name AS name',
            ['inst' => $inst, 'ids' => array_values(array_map('intval', $questionIds))]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['q']][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }

        return $out;
    }

    /**
     * Prerequisite concepts of the given concepts: (p)-[:PREREQUISITE_OF]->(c).
     *
     * @param  array<int, int>  $conceptIds
     * @return array<int, array<int, array{id: int, name: string}>> concept id => its prerequisites
     */
    public function prerequisites(int $inst, array $conceptIds): array
    {
        if ($conceptIds === []) {
            return [];
        }
        $rows = $this->rows(
            'MATCH (p:Concept)-[:PREREQUISITE_OF]->(c:Concept)
             WHERE p.sub_institute_id = $inst AND c.sub_institute_id = $inst AND c.conceptId IN $ids
             RETURN c.conceptId AS c, p.conceptId AS id, p.name AS name',
            ['inst' => $inst, 'ids' => array_values(array_map('intval', $conceptIds))]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['c']][] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];
        }

        return $out;
    }

    // ───────────────────────── plumbing ─────────────────────────

    /** @return array<int, array<int, int>> a => [b, …] */
    private function pairs(string $cypher, array $params): array
    {
        $out = [];
        foreach ($this->rows($cypher, $params) as $r) {
            if ($r['a'] === null || $r['b'] === null) {
                continue;
            }
            $out[(int) $r['a']][] = (int) $r['b'];
        }

        return array_map(static fn (array $v) => array_values(array_unique($v)), $out);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $cypher, array $params): array
    {
        $out = [];
        foreach ($this->neo4j->run($cypher, $params) as $row) {
            $out[] = $this->plain($row->toArray());
        }

        return $out;
    }

    private function plain(mixed $value): mixed
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }
        if (is_array($value)) {
            return array_map(fn ($v) => $this->plain($v), $value);
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return $value;
    }
}
