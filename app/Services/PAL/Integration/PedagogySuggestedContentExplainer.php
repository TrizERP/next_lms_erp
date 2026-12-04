<?php

namespace App\Services\PAL\Integration;

use App\Domain\AI\Configuration\AiConfigurationException;
use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Support\AiAuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Turns the evidence PedagogySuggestedContentContextRecorder already wrote into
 * `ai_audit_logs` into a short, grounded explanation for the student — the
 * GraphRAG generation half of a retrieval that already happened (the KG lookup
 * is CoherenceMapRepository::rootBlockers()/contentFor(), already run and
 * recorded by the time this class is ever called; it never re-queries the
 * graph here). Deliberately reads back the recorded evidence rather than
 * recomputing it live, so the explanation matches what the student actually
 * saw at suggestion time, not whatever the graph says right now.
 *
 * Three-state result (`ok` / `insufficient_evidence` / `model_unavailable`),
 * the same vocabulary ContentKnowledgeAnswerer uses elsewhere in PAL.
 */
class PedagogySuggestedContentExplainer
{
    public function __construct(private readonly AiModelClientFactory $aiFactory)
    {
    }

    /**
     * @return array{status:string, explanation:?string, message:?string, evidence:array<int, array<string, mixed>>, audit_log_id:?int}
     */
    public function explain(int $learnerId, int $subInstituteId, ?int $chapterId, ?int $auditLogId): array
    {
        if (!Schema::hasTable('ai_audit_logs')) {
            return $this->result('insufficient_evidence', null, 'No suggestion history is available yet.', [], null);
        }

        $row = $this->findAuditRow($learnerId, $subInstituteId, $chapterId, $auditLogId);

        if ($row === null) {
            return $this->result(
                'insufficient_evidence',
                null,
                'No suggested-content evidence has been recorded yet for this chapter.',
                [],
                null
            );
        }

        $payload = json_decode((string) $row->payload, true) ?: [];
        $weakConcepts = $payload['weak_concepts'] ?? [];
        $usedKg = (bool) ($row->knowledge_graph_used ?? false);

        if (!$usedKg || $weakConcepts === []) {
            return $this->result(
                'insufficient_evidence',
                null,
                'No knowledge-graph evidence (prerequisite blockers or targeted content) was recorded for this suggestion.',
                [],
                (int) $row->id
            );
        }

        $cacheKey = "pal.suggested_content.explanation.{$row->id}";
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $evidence = $this->hydrate($weakConcepts);

        $client = $this->aiFactory->for('pal_intelligence', $subInstituteId);

        if (!$client->isConfigured()) {
            return $this->result('model_unavailable', null, 'No AI model is configured for this institute.', $evidence, (int) $row->id);
        }

        try {
            $explanation = $client->chat(
                [
                    ['role' => 'system', 'content' => $this->systemPrompt()],
                    ['role' => 'user', 'content' => $this->userPrompt($evidence)],
                ],
                model: null,
                maxTokens: 1024,
                temperature: 0.3,
            );
        } catch (AiConfigurationException $exception) {
            return $this->result('model_unavailable', null, $exception->getMessage(), $evidence, (int) $row->id);
        } catch (Throwable $exception) {
            return $this->result('model_unavailable', null, 'The explanation could not be generated.', $evidence, (int) $row->id);
        }

        $explanation = trim((string) $explanation);

        if ($explanation === '') {
            return $this->result('model_unavailable', null, 'The explanation could not be generated.', $evidence, (int) $row->id);
        }

        $result = $this->result('ok', $explanation, null, $evidence, (int) $row->id);

        // The audit row is write-once (AiAuditLogger::record() only ever inserts), so
        // the evidence behind an explanation for a given row never changes.
        Cache::put($cacheKey, $result, now()->addHour());

        return $result;
    }

    /**
     * Never trusts a bare id: always re-checks it belongs to this learner/institute
     * before reading it, the same ownership discipline the rest of PAL applies.
     */
    private function findAuditRow(int $learnerId, int $subInstituteId, ?int $chapterId, ?int $auditLogId): ?object
    {
        $base = DB::table('ai_audit_logs')
            ->where('event_type', AiAuditLogger::RECOMMENDATION_DRAFTED)
            ->where('related_type', 'pal_suggested_content')
            ->where('subject_entity_key', 'student')
            ->where('subject_id', $learnerId)
            ->where('sub_institute_id', $subInstituteId);

        if ($auditLogId !== null) {
            return (clone $base)->where('id', $auditLogId)->first();
        }

        $candidates = (clone $base)->orderByDesc('id')->limit(5)->get();

        if ($chapterId !== null) {
            foreach ($candidates as $candidate) {
                $candidatePayload = json_decode((string) $candidate->payload, true) ?: [];
                if ((int) ($candidatePayload['chapter_id'] ?? 0) === $chapterId) {
                    return $candidate;
                }
            }
        }

        return $candidates->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $weakConcepts  Each item already carries
     *         concept_id, concept_name, mastery_level, root_cause_concept_ids,
     *         graph_content_ids — see PedagogySuggestedContentContextRecorder::record().
     * @return array<int, array<string, mixed>>
     */
    private function hydrate(array $weakConcepts): array
    {
        $allRootCauseIds = [];
        $allContentIds = [];

        foreach ($weakConcepts as $item) {
            $allRootCauseIds = array_merge($allRootCauseIds, $item['root_cause_concept_ids'] ?? []);
            $allContentIds = array_merge($allContentIds, $item['graph_content_ids'] ?? []);
        }

        $conceptNames = empty($allRootCauseIds) || !Schema::hasTable('lms_concept')
            ? collect()
            : DB::table('lms_concept')->whereIn('id', array_unique($allRootCauseIds))->pluck('name', 'id');

        $contentTitles = empty($allContentIds) || !Schema::hasTable('content_master')
            ? collect()
            : DB::table('content_master')->whereIn('id', array_unique($allContentIds))->pluck('title', 'id');

        return array_map(function (array $item) use ($conceptNames, $contentTitles) {
            return [
                'concept_name' => $item['concept_name'] ?? null,
                'mastery_level' => $item['mastery_level'] ?? null,
                'root_cause' => array_values(array_filter(array_map(
                    fn (int $id) => $conceptNames->has($id) ? ['id' => $id, 'name' => $conceptNames->get($id)] : null,
                    $item['root_cause_concept_ids'] ?? []
                ))),
                'graph_content' => array_values(array_filter(array_map(
                    fn (int $id) => $contentTitles->has($id) ? ['id' => $id, 'title' => $contentTitles->get($id)] : null,
                    $item['graph_content_ids'] ?? []
                ))),
            ];
        }, $weakConcepts);
    }

    private function systemPrompt(): string
    {
        return 'You are explaining to a K-12 student, in plain simple language, why specific content was '
            . 'suggested to them. Use only the concepts, mastery levels, and content titles given in the '
            . 'message — never invent a prerequisite, mastery figure, or content title that is not present '
            . 'in the input. Cite the concept and content by name. Keep the answer to 2-4 short, encouraging '
            . 'sentences addressed directly to the student.';
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     */
    private function userPrompt(array $evidence): string
    {
        $lines = [];

        foreach ($evidence as $item) {
            $conceptName = $item['concept_name'] ?? 'this concept';
            $mastery = $item['mastery_level'] ?? null;
            $line = sprintf('You are weak on "%s"%s.', $conceptName, $mastery !== null ? sprintf(' (mastery %s%%)', $mastery) : '');

            $rootCauseNames = array_map(fn (array $c) => $c['name'], $item['root_cause']);
            if ($rootCauseNames !== []) {
                $line .= ' Root cause prerequisite(s) not yet mastered: ' . implode(', ', $rootCauseNames) . '.';
            }

            $contentTitles = array_map(fn (array $c) => $c['title'], $item['graph_content']);
            if ($contentTitles !== []) {
                $line .= ' Content shown to help: ' . implode(', ', $contentTitles) . '.';
            }

            $lines[] = $line;
        }

        if ($lines === []) {
            $lines[] = 'No specific weak concepts were recorded.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array{status:string, explanation:?string, message:?string, evidence:array, audit_log_id:?int}
     */
    private function result(string $status, ?string $explanation, ?string $message, array $evidence, ?int $auditLogId): array
    {
        return [
            'status' => $status,
            'explanation' => $explanation,
            'message' => $message,
            'evidence' => $evidence,
            'audit_log_id' => $auditLogId,
        ];
    }
}
