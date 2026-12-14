<?php

namespace App\Services\Documents\Curriculum;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentAuditService;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\PdfEngine\CurriculumPdfPipelineService;
use App\Services\Documents\Extraction\PdfEngine\PdfExtractionResult;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Glue between the extraction job, the structure builder, the persistence service and the API:
 * keeps the proposal as a private artifact, tracks `curriculum_status` on the extraction row and
 * runs preview / approval. The status values are:
 *
 *   detected          structure read, no problems found; waiting for review
 *   needs_attention   structure read but the numbering has gaps, rows were rebuilt or ignored
 *   structure_failed  the structure could not be built (extraction itself is kept)
 *   storing           approval is writing to the database
 *   stored            every chapter is stored or matched and verified
 *   store_failed      approval failed; nothing was saved, the proposal is kept for a retry
 */
final class CurriculumStructureService
{
    public function __construct(
        private readonly CurriculumStructureBuilder $builder = new CurriculumStructureBuilder(),
        private readonly CurriculumPersistenceService $persistence = new CurriculumPersistenceService(),
    ) {
    }

    public function buildAndStore(DocumentMaster $document, ?DocumentPdfExtraction $record, PdfExtractionResult $result, DocumentStorageService $storage): void
    {
        if ($record === null) {
            return;
        }
        try {
            $proposal = $this->builder->build($result->document, (string) $document->original_file_name);
            $json = json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $path = sprintf('documents/extractions/%d/%d/v%d/%s/structure.json', $document->sub_institute_id, $document->id, $record->version_number, $result->jobId);
            $stored = $storage->putPrivate($path, $json);
            $v = $proposal['validation'];
            $record->forceFill([
                'curriculum_status' => $v['ok'] ? 'detected' : 'needs_attention',
                'structure_storage_path' => $stored['storage_path'],
                'structure_sha256' => $stored['checksum_sha256'],
                'curriculum_summary' => $this->summaryOf($proposal),
                'curriculum_stored_at' => null,
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $record->forceFill([
                'curriculum_status' => 'structure_failed',
                'curriculum_summary' => ['error' => 'The chapter structure could not be read from this document.'],
            ])->save();
        }
    }

    /** @return array<string,mixed> */
    public function summaryOf(array $proposal): array
    {
        $v = $proposal['validation'];

        return [
            'detected' => (int) $v['chapter_count'],
            'parts' => count(array_unique(array_map(fn ($c) => $c['part'] ?? '-', $proposal['chapters']))),
            'sequence_complete' => (bool) $v['sequence_complete'],
            'gaps' => $v['gaps'],
            'recovered_rows' => (int) $v['recovered_rows'],
            'ignored_rows' => count($v['ignored_rows'] ?? []),
            'standard_number' => $proposal['document']['standard_number'] ?? null,
            'subject_hint' => $proposal['document']['subject_hint'] ?? null,
            'academic_year' => $proposal['document']['academic_year_label'] ?? null,
            'matched' => null, 'stored' => null, 'pending' => (int) $v['chapter_count'], 'failed' => 0,
        ];
    }

    public function latestRecord(DocumentMaster $document): ?DocumentPdfExtraction
    {
        return app(CurriculumPdfPipelineService::class)->latestForDocument($document);
    }

    /** @return array<string,mixed>|null */
    public function loadProposal(DocumentMaster $document, DocumentStorageService $storage): ?array
    {
        $rec = $this->latestRecord($document);
        if (!$rec || !$rec->structure_storage_path) {
            return null;
        }
        $raw = $storage->get($rec->structure_storage_path);
        if ($rec->structure_sha256 && !hash_equals($rec->structure_sha256, hash('sha256', $raw))) {
            throw new CurriculumStoreException('The saved chapter structure no longer matches its checksum; extract the document again.');
        }

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    public function preview(DocumentMaster $document, DocumentStorageService $storage, array $overrides, ?int $userId): array
    {
        $proposal = $this->loadProposal($document, $storage) ?? throw new CurriculumStoreException('This document has no chapter structure yet.');
        $target = $this->persistence->resolveTarget((int) $document->sub_institute_id, $proposal, $overrides);
        $out = ['proposal' => $this->proposalForReview($proposal), 'target' => $target, 'plan' => null, 'plan_error' => null];
        if ($target['ok']) {
            try {
                $out['plan'] = $this->persistence->preview($document, $proposal, $overrides, $userId);
            } catch (CurriculumStoreException $e) {
                $out['plan_error'] = $e->getMessage();
            }
        }

        return $out;
    }

    /**
     * Approve: store everything or nothing. Safe to call again after a failure or after success.
     *
     * @return array<string,mixed> the storage summary
     */
    public function approve(DocumentMaster $document, DocumentStorageService $storage, array $overrides, int $userId): array
    {
        $rec = $this->latestRecord($document) ?? throw new CurriculumStoreException('This document has no extraction yet.');
        if (!in_array($rec->status, ['completed', 'needs_review'], true) || !$rec->structure_storage_path) {
            throw new CurriculumStoreException('The extraction is not finished, so there is nothing to approve yet.');
        }
        $proposal = $this->loadProposal($document, $storage);
        $markdown = $rec->markdown_storage_path ? $storage->get($rec->markdown_storage_path) : '';

        $priorSummary = $rec->curriculum_status === 'stored' && is_array($rec->curriculum_summary) ? $rec->curriculum_summary : null;
        $rec->forceFill(['curriculum_status' => 'storing'])->save();
        try {
            $summary = $this->persistence->persist($document, $proposal, $markdown, $overrides, $userId);
        } catch (CurriculumStoreException $e) {
            $this->markFailed($rec, $proposal, $e->getMessage());
            DocumentAuditService::log($document, 'curriculum_store_failed', $userId, ['reason' => mb_substr($e->getMessage(), 0, 300)]);
            throw $e;
        }

        // The undo journal is kept as a private file, not in the summary the screens read.
        $alignment = null;
        if (!empty($summary['alignment']['journal'])) {
            $journalJson = json_encode($summary['alignment']['journal'], JSON_THROW_ON_ERROR);
            $file = $storage->putPrivate(
                sprintf('documents/extractions/%d/%d/curriculum-realign-%s.json', $document->sub_institute_id, $document->id, now()->format('YmdHis')),
                $journalJson
            );
            $alignment = ['journal_path' => $file['storage_path'], 'journal_sha256' => $file['checksum_sha256'], 'dependent_rows' => $summary['alignment']['dependent_rows'], 'aligned_at' => now()->toIso8601String()];
            DocumentAuditService::log($document, 'curriculum_subject_aligned', $userId, ['rows' => $summary['alignment']['dependent_rows'], 'journal' => $file['storage_path']]);
        }
        unset($summary['alignment']['journal']);

        $stored = $summary['chapters']['matched'] + $summary['chapters']['created'];
        $complete = $stored === $summary['chapters']['detected'] && $summary['chapters']['failed'] === 0;
        $base = $this->summaryOf($proposal);
        // A repeated approval creates nothing and sees every chapter as "matched". Keep the first run's
        // matched / newly stored split so the Curriculum tab does not turn "9 matched, 7 new" into "16 matched, 0 new".
        $keepFirstRun = $priorSummary !== null && $complete && $summary['chapters']['created'] === 0
            && ($priorSummary['stored'] ?? 0) + ($priorSummary['matched'] ?? 0) === $summary['chapters']['detected'];
        $rec->forceFill([
            'curriculum_status' => $complete ? 'stored' : 'store_failed',
            'curriculum_summary' => array_merge($base, $keepFirstRun ? [
                'matched' => $priorSummary['matched'], 'stored' => $priorSummary['stored'],
                'pending' => 0, 'failed' => 0,
                'target' => $summary['target'], 'extraction_id' => $summary['extraction_id'],
                'units' => $priorSummary['units'] ?? $summary['units'], 'topics' => $priorSummary['topics'] ?? $summary['topics'],
                'outcomes' => $priorSummary['outcomes'] ?? $summary['outcomes'], 'textbook' => $summary['textbook'],
                'warnings' => array_slice($summary['warnings'], 0, 30),
                'chapter_ids' => $priorSummary['chapter_ids'] ?? [], 'reverified_at' => now()->toIso8601String(),
                'alignment' => $alignment ?? ($priorSummary['alignment'] ?? null),
            ] : [
                'matched' => $summary['chapters']['matched'], 'stored' => $summary['chapters']['created'],
                'pending' => $summary['chapters']['detected'] - $stored, 'failed' => $summary['chapters']['failed'],
                'target' => $summary['target'], 'extraction_id' => $summary['extraction_id'],
                'units' => $summary['units'], 'topics' => $summary['topics'], 'outcomes' => $summary['outcomes'],
                'alignment' => $alignment,
                'textbook' => $summary['textbook'], 'warnings' => array_slice($summary['warnings'], 0, 30),
                'chapter_ids' => array_map(fn ($i) => ['sequence' => $i['sequence'], 'name' => $i['name'], 'chapter_id' => $i['chapter_id'], 'unit_id' => $i['unit_id'], 'status' => $i['status']], $summary['chapters']['items']),
            ]),
            'curriculum_stored_at' => $complete ? now() : null,
        ])->save();

        if ($complete) {
            DB::table('document_master')->where('id', $document->id)->update(['processing_status' => 'done', 'updated_at' => now()]);
        }
        DocumentAuditService::log($document, 'curriculum_stored', $userId, [
            'curriculum_id' => $summary['target']['curriculum_id'], 'matched' => $summary['chapters']['matched'], 'created' => $summary['chapters']['created'],
        ]);

        return $summary;
    }

    /**
     * Put the rows moved by "align subject" back on their old subject, from the journal saved at approval.
     * Only rows that still carry the subject the alignment gave them are restored.
     *
     * @return array<string,int> rows restored per table
     */
    public function undoAlignment(DocumentMaster $document, DocumentStorageService $storage, ?int $userId): array
    {
        $rec = $this->latestRecord($document);
        $al = is_array($rec?->curriculum_summary) ? ($rec->curriculum_summary['alignment'] ?? null) : null;
        if (!$rec || empty($al['journal_path'])) {
            throw new CurriculumStoreException('This document has no subject alignment to undo.');
        }
        $raw = $storage->get($al['journal_path']);
        if (!hash_equals((string) ($al['journal_sha256'] ?? ''), hash('sha256', $raw))) {
            throw new CurriculumStoreException('The alignment journal no longer matches its checksum, so it was not used.');
        }
        $restored = $this->persistence->undoAlignment(json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        $summary = $rec->curriculum_summary;
        $summary['alignment'] = $al + ['undone_at' => now()->toIso8601String(), 'restored_rows' => $restored];
        $rec->forceFill(['curriculum_summary' => $summary])->save();
        DocumentAuditService::log($document, 'curriculum_subject_alignment_undone', $userId, ['rows' => $restored]);

        return $restored;
    }

    private function markFailed(DocumentPdfExtraction $rec, array $proposal, string $reason): void
    {
        $rec->forceFill([
            'curriculum_status' => 'store_failed',
            'curriculum_summary' => array_merge($this->summaryOf($proposal), ['error' => mb_substr($reason, 0, 500), 'failed' => (int) count($proposal['chapters'])]),
        ])->save();
    }

    /** Proposal as the review screen needs it (no bulky page data). @return array<string,mixed> */
    public function proposalForReview(array $proposal): array
    {
        return [
            'document' => $proposal['document'], 'validation' => $proposal['validation'], 'method' => $proposal['method'],
            'goals' => $proposal['goals'],
            'competencies_defined' => count($proposal['competencies']),
            'chapters' => array_map(fn ($c) => [
                'sequence' => $c['sequence'], 'printed_number' => $c['printed_number'], 'part' => $c['part'], 'name' => $c['name'],
                'periods' => $c['periods'], 'topics' => array_column($c['topics'], 'name'), 'competency_codes' => $c['competency_codes'],
                'unknown_codes' => $c['unknown_codes'], 'outcomes' => $c['outcomes'], 'pages' => $c['pages'], 'source' => $c['source'],
                'warnings' => $c['warnings'],
            ], $proposal['chapters']),
        ];
    }

    /** The label the Curriculum tab shows, from existing backend values. */
    public static function uiStage(?DocumentPdfExtraction $rec, string $docStatus): string
    {
        if ($rec === null) {
            return $docStatus === 'done' ? 'completed' : ($docStatus === 'failed' ? 'failed' : 'pending');
        }
        $cs = $rec->curriculum_status;
        if ($cs === 'stored') {
            return 'completed';
        }
        if ($cs === 'storing') {
            return 'storing_data';
        }
        if ($cs === 'store_failed' || $cs === 'structure_failed') {
            return 'failed';
        }
        return match ($rec->status) {
            'queued' => 'pending',
            'processing' => match (true) {
                in_array($rec->stage, ['ocr', 'ocr_running', 'running_ocr'], true) || str_contains((string) $rec->stage, 'ocr') => 'running_ocr',
                str_contains((string) $rec->stage, 'valid') || str_contains((string) $rec->stage, 'final') => 'validating',
                default => 'extracting_text',
            },
            'completed', 'needs_review' => in_array($cs, ['detected', 'needs_attention'], true) ? 'awaiting_review' : 'validating',
            'partial', 'failed', 'cancelled' => 'failed',
            default => 'pending',
        };
    }
}
