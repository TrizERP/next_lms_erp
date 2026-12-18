<?php

namespace App\Services\Documents\Curriculum;

use App\Models\Documents\DocumentMaster;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Writes an approved curriculum structure proposal into the existing curriculum tables:
 * document_extractions -> lms_curriculum -> lms_units -> chapter_master -> topic_master and
 * lms_learning_outcomes (goal -> competency -> learning outcome).
 *
 * Rules that make it safe to run twice, or concurrently:
 *  - everything is matched before it is created (units by name inside the curriculum, chapters by unit and
 *    then by name, topics by name inside the chapter, outcomes by code), so a second run finds its own rows;
 *  - the whole write is one transaction behind a named lock per tenant/standard/subject/year, and a final
 *    read-back inside the transaction must find every proposed chapter or the transaction is rolled back;
 *  - nothing is deleted, and an existing value is only filled when it is empty (name, periods, topics list);
 *  - preview() runs the same code with writes switched off, so what the reviewer sees is what approval does.
 */
final class CurriculumPersistenceService
{
    private bool $write = true;
    private int $fakeId = 0;
    /** @var array<string,int> */
    private array $counts = [];
    /** @var list<string> */
    private array $warnings = [];
    /** Rows moved to another subject by the align option: [table, from, to] => ids, kept so the move can be undone. @var array<string,array{table:string,from:int,to:int,ids:list<int>}> */
    private array $journal = [];
    /** Dependent rows that would move (or moved), per table. @var array<string,int> */
    private array $dependentRows = [];
    /** @var list<string>|null */
    private ?array $dependentTables = null;

    // ---------------------------------------------------------------- target resolution

    /**
     * Resolve standard, subject and year for the proposal. Read-only.
     *
     * @param array<string,mixed> $overrides standard_id, subject_id, syear, curriculum_id from the reviewer
     * @return array<string,mixed>
     */
    public function resolveTarget(int $tenantId, array $proposal, array $overrides = []): array
    {
        $doc = (array) ($proposal['document'] ?? []);
        $errors = [];

        $stdQuery = DB::table('standard')->where('sub_institute_id', $tenantId);
        $standard = null;
        $stdCandidates = [];
        $number = $doc['standard_number'] ?? null;
        foreach ($stdQuery->get() as $s) {
            $n = $this->standardNumber((string) $s->name);
            if ($number !== null && $n === (int) $number) {
                $stdCandidates[] = $s;
            }
        }
        if (!empty($overrides['standard_id'])) {
            $standard = DB::table('standard')->where('sub_institute_id', $tenantId)->where('id', (int) $overrides['standard_id'])->first();
            if (!$standard) {
                $errors[] = 'The chosen standard does not belong to this school.';
            }
        } elseif (count($stdCandidates) === 1) {
            $standard = $stdCandidates[0];
        } elseif ($stdCandidates === []) {
            $errors[] = 'The standard could not be read from the document; choose it.';
        } else {
            $errors[] = 'More than one standard matches the document; choose it.';
        }

        $subject = null;
        $subjectCandidates = [];
        if ($standard) {
            $hint = $this->norm((string) ($doc['subject_hint'] ?? ''));
            $rows = DB::table('sub_std_map as m')
                ->join('subject as s', 's.id', '=', 'm.subject_id')
                ->where('m.standard_id', $standard->id)
                ->where('m.status', 1)
                ->whereNull('m.deleted_at')
                ->where('s.sub_institute_id', $tenantId)
                ->select('s.id', 's.subject_name', 'm.display_name', 'm.id as map_id')
                ->get();
            $exact = [];
            foreach ($rows as $r) {
                $a = $this->norm((string) $r->subject_name);
                $b = $this->norm((string) $r->display_name);
                $match = 'none';
                if ($hint !== '' && ($a === $hint || $b === $hint)) {
                    $match = 'exact';
                    $exact[] = $r;
                } elseif ($hint !== '' && ($a !== '' && (str_contains($a, $hint) || str_contains($hint, $a)))) {
                    $match = 'partial';
                }
                $subjectCandidates[] = ['id' => (int) $r->id, 'name' => $r->display_name ?: $r->subject_name, 'match' => $match];
            }
            if (!empty($overrides['subject_id'])) {
                $subject = $rows->firstWhere('id', (int) $overrides['subject_id']);
                if (!$subject) {
                    $errors[] = 'The chosen subject is not mapped to this standard (sub_std_map).';
                }
            } elseif (count($exact) === 1) {
                $subject = $exact[0];
            } else {
                $errors[] = $exact === [] ? 'The subject could not be matched to a subject of this standard; choose it.' : 'More than one subject matches; choose it.';
            }
        }

        $syear = !empty($overrides['syear']) ? (int) $overrides['syear'] : (isset($doc['syear']) ? (int) $doc['syear'] : null);
        if (!$syear) {
            $errors[] = 'The academic year could not be read from the document; enter it.';
        }

        return [
            'ok' => $errors === [] && $standard && $subject && $syear,
            'errors' => $errors,
            'standard' => $standard ? ['id' => (int) $standard->id, 'name' => $standard->name, 'grade_id' => $standard->grade_id] : null,
            'subject' => $subject ? ['id' => (int) $subject->id, 'name' => $subject->display_name ?: $subject->subject_name] : null,
            'syear' => $syear,
            'standard_candidates' => array_map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->name], $stdCandidates),
            'subject_candidates' => $subjectCandidates,
        ];
    }

    // ---------------------------------------------------------------- public entry points

    /** @return array<string,mixed> what approval would do, with nothing written */
    public function preview(DocumentMaster $doc, array $proposal, array $overrides, ?int $userId): array
    {
        return $this->run($doc, $proposal, '', $overrides, $userId, false);
    }

    /**
     * Store the proposal. Throws on any failure after rolling the transaction back.
     *
     * @return array<string,mixed>
     */
    public function persist(DocumentMaster $doc, array $proposal, string $markdown, array $overrides, ?int $userId): array
    {
        return $this->run($doc, $proposal, $markdown, $overrides, $userId, true);
    }

    // ---------------------------------------------------------------- the work

    private function run(DocumentMaster $doc, array $proposal, string $markdown, array $o, ?int $userId, bool $write): array
    {
        $this->write = $write;
        $this->fakeId = 0;
        $this->counts = [];
        $this->warnings = [];
        $this->journal = [];
        $this->dependentRows = [];

        $tenant = (int) $doc->sub_institute_id;
        $target = $this->resolveTarget($tenant, $proposal, $o);
        if (!$target['ok']) {
            throw new CurriculumStoreException('Choose the standard, subject and year before approving: ' . implode(' ', $target['errors']));
        }
        $chapters = (array) ($proposal['chapters'] ?? []);
        if ($chapters === []) {
            throw new CurriculumStoreException('The document has no chapters to store.');
        }
        if (!empty($proposal['validation']['gaps']) && empty($o['accept_gaps'])) {
            throw new CurriculumStoreException('The chapter numbering has gaps; fix the extraction or approve with the gaps accepted.');
        }

        $lockKey = sprintf('curr:%d:%d:%d:%d', $tenant, $target['standard']['id'], $target['subject']['id'], $target['syear']);
        $locked = $write && $this->acquireLock($lockKey);
        try {
            if (!$write) {
                return $this->body($doc, $proposal, $markdown, $o, $userId, $target);
            }

            $result = DB::transaction(fn () => $this->body($doc, $proposal, $markdown, $o, $userId, $target));
            // Chapters and topics changed: Course Master must rebuild its cached list for this standard and subject.
            \App\Support\ChapterMasterCache::bump($tenant, (int) $target['standard']['id'], (int) $target['subject']['id']);

            return $result;
        } catch (CurriculumStoreException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new CurriculumStoreException('Storing the curriculum failed and nothing was saved: ' . $e->getMessage(), 0, $e);
        } finally {
            if ($locked) {
                $this->releaseLock($lockKey);
            }
        }
    }

    /** @return array<string,mixed> */
    private function body(DocumentMaster $doc, array $proposal, string $markdown, array $o, ?int $userId, array $target): array
    {
        $tenant = (int) $doc->sub_institute_id;
        $std = $target['standard'];
        $sub = $target['subject'];
        $syear = (int) $target['syear'];
        $chapters = (array) $proposal['chapters'];

        $extractionId = $this->extraction($doc, $proposal, $markdown, $target);
        [$curriculum, $curriculumCreated] = $this->curriculum($doc, $proposal, $target, $extractionId, (int) ($o['curriculum_id'] ?? 0));
        $curriculumId = (int) $curriculum['id'];

        $units = DB::table('lms_units')->where('curriculum_id', $curriculumId)->orderBy('unit_number')->orderBy('id')->get()->all();
        $claimedUnits = [];
        $items = [];
        $unitByGroup = [];

        foreach ($chapters as $ch) {
            $groupKey = !empty($ch['unit_name']) ? 'u:' . $this->norm((string) $ch['unit_name']) : 'c:' . $ch['sequence'];
            $unitName = !empty($ch['unit_name']) ? (string) $ch['unit_name'] : (string) $ch['name'];
            if (!isset($unitByGroup[$groupKey])) {
                $unitByGroup[$groupKey] = $this->unit($curriculumId, $units, $claimedUnits, $unitName, $ch, $extractionId, $chapters, !empty($ch['unit_name']));
            }
            $unit = $unitByGroup[$groupKey];

            $item = $this->chapter($ch, $unit, $target, $curriculumId, $extractionId, $userId, !empty($o['align_subject']));
            $item['topics'] = $this->topics($ch, $item['chapter_id'], $tenant, $syear, $extractionId, $userId, !empty($o['merge_topics']));
            $items[] = $item;
        }

        $outcomes = $this->outcomes($proposal, $items, $curriculumId, $target, $extractionId, !empty($o['fill_existing_chapter_outcomes']));

        // Final read-back: every proposed chapter must exist, in this tenant and standard, before we say stored.
        $missing = [];
        if ($this->write) {
            foreach ($items as $it) {
                $row = DB::table('chapter_master')->where('id', $it['chapter_id'])->where('sub_institute_id', $tenant)->where('standard_id', $std['id'])->first();
                if (!$row) {
                    $missing[] = $it['name'];
                }
            }
            if ($missing !== []) {
                throw new CurriculumStoreException('These chapters could not be stored, so nothing was saved: ' . implode('; ', $missing));
            }
        }

        $matched = count(array_filter($items, fn ($i) => $i['status'] === 'matched'));
        $created = count($items) - $matched;

        return [
            'preview' => !$this->write,
            'target' => [
                'standard_id' => $std['id'], 'standard_name' => $std['name'],
                'subject_id' => $sub['id'], 'subject_name' => $sub['name'],
                'syear' => $syear, 'curriculum_id' => $curriculumId, 'curriculum_created' => $curriculumCreated,
            ],
            'extraction_id' => $extractionId,
            'chapters' => [
                'detected' => count($chapters), 'matched' => $matched, 'created' => $created, 'failed' => 0,
                'items' => $items,
            ],
            'units' => [
                'reused' => $this->counts['units_reused'] ?? 0, 'created' => $this->counts['units_created'] ?? 0,
                'filled' => $this->counts['units_filled'] ?? 0,
            ],
            'topics' => [
                'created' => $this->counts['topics_created'] ?? 0, 'existing' => $this->counts['topics_existing'] ?? 0,
                'chapters_skipped' => $this->counts['topics_chapters_skipped'] ?? 0,
            ],
            'outcomes' => $outcomes,
            'textbook' => $this->textbookStatus($tenant, $std['id'], $sub['id'], $items),
            'alignment' => $this->dependentRows === [] && $this->journal === [] ? null : [
                'dependent_rows' => $this->dependentRows,
                'journal' => array_values($this->journal),
            ],
            'warnings' => $this->warnings,
        ];
    }

    // ---------------------------------------------------------------- document_extractions

    private function extraction(DocumentMaster $doc, array $proposal, string $markdown, array $target): int
    {
        $tenant = (int) $doc->sub_institute_id;
        $sha = (string) ($proposal['source']['sha256'] ?? $doc->checksum_sha256);
        $existing = DB::table('document_extractions')
            ->where('document_type', 'Curriculum')->where('sub_institute_id', $tenant)
            ->where('standard_id', $target['standard']['id'])->where('subject_id', $target['subject']['id'])
            ->where('content_sha256', $sha)->orderBy('id')->first();
        if ($existing) {
            $this->counts['extraction_reused'] = 1;

            return (int) $existing->id;
        }
        $this->counts['extraction_created'] = 1;

        return $this->insert('document_extractions', [
            'document_type' => 'Curriculum',
            'document_tittle' => mb_substr((string) ($proposal['document']['title'] ?? $doc->title), 0, 190),
            'standard' => $this->standardNumber((string) $target['standard']['name']),
            'standard_id' => $target['standard']['id'],
            'subject_name' => $target['subject']['name'],
            'subject_id' => $target['subject']['id'],
            'sub_institute_id' => $tenant,
            'syear' => $target['syear'],
            'pdf_url' => 'uploaded',
            'md_content' => $markdown,
            'json_content' => json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'page_count' => (int) ($proposal['source']['pages'] ?? 0),
            'image_extracted' => 0,
            'extraction_metadata' => json_encode([
                'source' => 'idms_pdf_engine', 'document_id' => (int) $doc->id, 'file_name' => $doc->original_file_name,
                'builder_version' => $proposal['builder_version'] ?? null, 'method' => $proposal['method'] ?? null,
            ], JSON_UNESCAPED_UNICODE),
            'content_sha256' => $sha,
            'extraction_status' => 'extracted',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ---------------------------------------------------------------- lms_curriculum

    /** @return array{0:array<string,mixed>,1:bool} */
    private function curriculum(DocumentMaster $doc, array $proposal, array $target, int $extractionId, int $forcedId): array
    {
        $tenant = (int) $doc->sub_institute_id;
        $q = DB::table('lms_curriculum')->where('sub_institute_id', $tenant)
            ->where('standard_id', $target['standard']['id'])->where('subject_id', $target['subject']['id'])->where('syear', $target['syear']);
        if ($forcedId > 0) {
            $q->where('id', $forcedId);
        }
        $rows = $q->orderBy('id')->get();
        if ($rows->count() > 1) {
            throw new CurriculumStoreException('More than one curriculum already exists for this standard, subject and year; choose which one to update.');
        }
        if ($rows->count() === 1) {
            $this->counts['curriculum_reused'] = 1;

            return [(array) $rows->first(), false];
        }
        $id = $this->insert('lms_curriculum', [
            'extraction_id' => $extractionId,
            'sub_institute_id' => $tenant,
            'grade_id' => $target['standard']['grade_id'],
            'standard_id' => $target['standard']['id'],
            'subject_id' => $target['subject']['id'],
            'curriculum_name' => mb_substr(trim($target['subject']['name'] . ' Curriculum'), 0, 250),
            'syear' => $target['syear'],
            'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [['id' => $id], true];
    }

    // ---------------------------------------------------------------- lms_units

    /**
     * @param list<object> $units
     * @param array<int,bool> $claimed
     * @return array<string,mixed>
     */
    private function unit(int $curriculumId, array $units, array &$claimed, string $name, array $ch, int $extractionId, array $all, bool $grouped): array
    {
        $norm = $this->norm($name);
        $best = null;
        // Pass 1: same name. Pass 2: one name contains the other or they are 85% alike. Pass 3: same unit
        // number and at least 60% alike (a renamed unit). A unit is never claimed twice.
        foreach ([1, 2, 3] as $pass) {
            $bestScore = 0.0;
            foreach ($units as $u) {
                if (isset($claimed[$u->id])) {
                    continue;
                }
                $n = $this->norm((string) $u->name);
                similar_text($n, $norm, $pct);
                $ok = match ($pass) {
                    1 => $n === $norm,
                    2 => $this->sameName($n, $norm) ,
                    default => (int) $u->unit_number === (int) ($grouped ? ($ch['unit_number'] ?? 0) : $ch['sequence']) && $pct >= 60,
                };
                if ($ok && $pct > $bestScore) {
                    $best = $u;
                    $bestScore = $pct;
                }
            }
            if ($best) {
                break;
            }
        }
        $topicNames = array_column((array) ($ch['topics'] ?? []), 'name');
        if ($best) {
            $claimed[$best->id] = true;
            $this->counts['units_reused'] = ($this->counts['units_reused'] ?? 0) + 1;
            $fill = [];
            if ($best->planned_periods === null && ($ch['periods'] ?? null) !== null && !$grouped) {
                $fill['planned_periods'] = (int) $ch['periods'];
            }
            $uc = trim((string) $best->unit_chapters);
            if (($uc === '' || $uc === '[]' || $uc === 'null') && $topicNames !== [] && !$grouped) {
                $fill['unit_chapters'] = json_encode($topicNames, JSON_UNESCAPED_UNICODE);
            }
            if ($fill !== []) {
                $this->update('lms_units', $best->id, $fill + ['updated_at' => now()]);
                $this->counts['units_filled'] = ($this->counts['units_filled'] ?? 0) + 1;
            }

            return ['id' => (int) $best->id, 'created' => false, 'name' => $best->name];
        }
        $id = $this->insert('lms_units', [
            'extraction_id' => $extractionId,
            'unit_chapters' => $grouped ? null : json_encode($topicNames, JSON_UNESCAPED_UNICODE),
            'curriculum_id' => $curriculumId,
            'unit_number' => min(255, (int) ($grouped ? ($ch['unit_number'] ?? $ch['sequence']) : $ch['sequence'])),
            'name' => mb_substr($name, 0, 195),
            'total_marks' => 0,
            'planned_periods' => $grouped ? null : ($ch['periods'] ?? null),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->counts['units_created'] = ($this->counts['units_created'] ?? 0) + 1;

        return ['id' => $id, 'created' => true, 'name' => $name];
    }

    // ---------------------------------------------------------------- chapter_master

    /** @return array<string,mixed> */
    private function chapter(array $ch, array $unit, array $target, int $curriculumId, int $extractionId, ?int $userId, bool $alignSubject): array
    {
        $tenant = DB::table('standard')->where('id', $target['standard']['id'])->value('sub_institute_id');
        $std = $target['standard']['id'];
        $norm = $this->norm((string) $ch['name']);

        $found = null;
        $inUnit = $unit['created'] ? collect() : DB::table('chapter_master')->where('unit_id', $unit['id'])->where('sub_institute_id', $tenant)->where('standard_id', $std)->orderBy('id')->get();
        if ($inUnit->count() === 1) {
            $found = $inUnit->first();
        } elseif ($inUnit->count() > 1) {
            $found = $inUnit->first(fn ($r) => $this->norm((string) $r->chapter_name) === $norm);
            if (!$found) {
                throw new CurriculumStoreException('The unit "' . $unit['name'] . '" already has several chapters and none matches "' . $ch['name'] . '".');
            }
        } else {
            // No chapter under the unit: look for the same chapter not yet attached to one.
            $found = DB::table('chapter_master')->where('sub_institute_id', $tenant)->where('standard_id', $std)
                ->where('subject_id', $target['subject']['id'])->where('syear', $target['syear'])->whereNull('unit_id')
                ->orderBy('id')->get()->first(fn ($r) => $this->norm((string) $r->chapter_name) === $norm);
        }

        $item = [
            'sequence' => $ch['sequence'], 'printed_number' => $ch['printed_number'], 'part' => $ch['part'],
            'name' => $ch['name'], 'unit_id' => $unit['id'], 'periods' => $ch['periods'],
            'source' => $ch['source'] ?? 'table', 'warnings' => $ch['warnings'] ?? [],
        ];

        if ($found) {
            $fill = [];
            if ($found->unit_id === null) {
                $fill['unit_id'] = $unit['id'];
            }
            if ($found->no_of_periods === null && ($ch['periods'] ?? null) !== null) {
                $fill['no_of_periods'] = (int) $ch['periods'];
            }
            if ($found->extraction_id === null) {
                $fill['extraction_id'] = $extractionId;
            }
            if (($found->source_type ?? null) === 'textbook') {
                // A chapter a textbook stored for itself is now confirmed by the curriculum: it becomes a curriculum chapter.
                $fill['source_type'] = null;
            }
            if ((int) $found->subject_id !== (int) $target['subject']['id']) {
                $item['subject_mismatch'] = ['stored_subject_id' => (int) $found->subject_id, 'curriculum_subject_id' => (int) $target['subject']['id'], 'aligned' => $alignSubject];
                if ($alignSubject) {
                    $fill['subject_id'] = (int) $target['subject']['id'];
                    $item['subject_mismatch']['dependent_rows'] = $this->realignDependents((int) $found->id, (int) $found->subject_id, (int) $target['subject']['id'], (int) $std, (int) $tenant);
                    $this->journalAdd('chapter_master', (int) $found->subject_id, (int) $target['subject']['id'], (int) $found->id);
                } else {
                    $this->warnings[] = "Chapter {$found->id} \"{$found->chapter_name}\" is stored under subject {$found->subject_id}, not the curriculum's subject {$target['subject']['id']}; left as is.";
                }
            }
            if ($fill !== []) {
                $this->update('chapter_master', (int) $found->id, $fill + ['updated_at' => now()]);
                $item['filled'] = array_keys($fill);
            }
            $this->counts['chapters_matched'] = ($this->counts['chapters_matched'] ?? 0) + 1;

            return $item + ['status' => 'matched', 'chapter_id' => (int) $found->id, 'stored_name' => $found->chapter_name];
        }

        $id = $this->insert('chapter_master', [
            'extraction_id' => $extractionId,
            'unit_id' => $unit['id'],
            'syear' => $target['syear'],
            'sub_institute_id' => $tenant,
            'grade_id' => $target['standard']['grade_id'],
            'standard_id' => $std,
            'subject_id' => $target['subject']['id'],
            'chapter_name' => mb_substr((string) $ch['name'], 0, 245),
            'no_of_periods' => $ch['periods'],
            'extraction_confidence' => round((float) ($ch['confidence'] ?? 0.9), 3),
            'availability' => 1,
            'show_hide' => 1,
            'sort_order' => (int) $ch['sequence'],
            'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->counts['chapters_created'] = ($this->counts['chapters_created'] ?? 0) + 1;

        return $item + ['status' => $this->write ? 'created' : 'will_create', 'chapter_id' => $id, 'stored_name' => $ch['name']];
    }

    // ---------------------------------------------------------------- topic_master

    /** @return array<string,int> */
    private function topics(array $ch, int $chapterId, int $tenant, int $syear, int $extractionId, ?int $userId, bool $mergeWithOtherSources): array
    {
        $wanted = [];
        foreach ((array) ($ch['topics'] ?? []) as $t) {
            $k = $this->norm((string) $t['name']);
            if ($k !== '' && !isset($wanted[$k])) {
                $wanted[$k] = $t;
            }
        }
        $existing = $chapterId > 0 ? DB::table('topic_master')->where('chapter_id', $chapterId)->get() : collect();
        // Topics that came from another source (a textbook extraction) are authoritative: the curriculum
        // outline is not mixed into them.
        $foreign = $existing->filter(fn ($r) => (int) $r->extraction_id !== $extractionId);
        if ($foreign->isNotEmpty() && !$mergeWithOtherSources) {
            $this->counts['topics_chapters_skipped'] = ($this->counts['topics_chapters_skipped'] ?? 0) + 1;

            return ['created' => 0, 'existing' => $existing->count(), 'skipped' => count($wanted)];
        }
        $have = [];
        foreach ($existing as $r) {
            $have[$this->norm((string) $r->name)] = true;
        }
        $created = 0;
        $kept = 0;
        $order = 0;
        foreach ($wanted as $k => $t) {
            $order++;
            if (isset($have[$k])) {
                $kept++;
                continue;
            }
            $this->insert('topic_master', [
                'sub_institute_id' => $tenant, 'chapter_id' => $chapterId, 'extraction_id' => $extractionId,
                'main_topic_id' => 0, 'name' => mb_substr((string) $t['name'], 0, 245),
                'topic_show_hide' => 1, 'topic_sort_order' => $order, 'syear' => $syear, 'created_by' => $userId,
                'source_evidence' => 'Curriculum PDF, page ' . ($t['page'] ?? '?'),
                'evidence_verified' => 1, 'confidence' => 0.9,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $created++;
        }
        $this->counts['topics_created'] = ($this->counts['topics_created'] ?? 0) + $created;
        $this->counts['topics_existing'] = ($this->counts['topics_existing'] ?? 0) + $kept;

        return ['created' => $created, 'existing' => $kept, 'skipped' => 0];
    }

    // ---------------------------------------------------------------- lms_learning_outcomes

    /** @return array<string,mixed> */
    private function outcomes(array $proposal, array $items, int $curriculumId, array $target, int $extractionId, bool $fillExisting): array
    {
        $std = $target['standard']['id'];
        $sub = $target['subject']['id'];
        $existing = DB::table('lms_learning_outcomes')->where('curriculum_id', $curriculumId)->get();
        $goalRows = [];
        $compRows = [];
        $loByChapter = [];
        foreach ($existing as $r) {
            $code = CurriculumStructureBuilder::normaliseCode((string) $r->code);
            if ($r->type === 'goal') {
                $goalRows[$code] = (int) $r->id;
            } elseif ($r->type === 'competency') {
                $compRows[$code][(int) $r->chapter_id] = (int) $r->id;
            } elseif ($r->type === 'learning_outcome') {
                $loByChapter[(int) $r->chapter_id] = ($loByChapter[(int) $r->chapter_id] ?? 0) + 1;
            }
        }
        $haveDesc = [];
        foreach ($existing as $r) {
            if ($r->type === 'learning_outcome') {
                $haveDesc[(int) $r->chapter_id . '|' . $this->norm((string) $r->description)] = true;
            }
        }
        $defs = [];
        foreach ((array) ($proposal['competencies'] ?? []) as $c) {
            $defs[$c['code']] = $c;
        }
        $goalDefs = [];
        foreach ((array) ($proposal['goals'] ?? []) as $g) {
            $goalDefs[$g['code']] = $g;
        }
        $stats = [
            'rows_before' => $existing->count(), 'goals_existing' => 0, 'goals_created' => 0,
            'competency_links_expected' => 0, 'competency_links_existing' => 0, 'competency_links_created' => 0,
            'competency_links_unresolved' => [], 'learning_outcomes_existing_rows' => 0,
            'learning_outcomes_created' => 0, 'learning_outcomes_chapter_level' => 0, 'learning_outcomes_unmapped' => 0, 'learning_outcomes_unmapped_detail' => [],
            'db_competencies_not_cited_by_pdf' => [], 'competency_links_missing_on_existing_chapters' => [],
        ];

        $goalId = function (string $code) use (&$goalRows, $goalDefs, $curriculumId, $std, $sub, $extractionId, &$stats): ?int {
            if (isset($goalRows[$code])) {
                return $goalRows[$code];
            }
            if (!isset($goalDefs[$code])) {
                return null;
            }
            $id = $this->insert('lms_learning_outcomes', [
                'extraction_id' => $extractionId, 'curriculum_id' => $curriculumId, 'standard_id' => $std, 'subject_id' => $sub,
                'chapter_id' => 0, 'parent_id' => null, 'code' => 'CG ' . substr($code, 2), 'type' => 'goal',
                'description' => $goalDefs[$code]['description'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $stats['goals_created']++;

            return $goalRows[$code] = $id;
        };
        $stats['goals_existing'] = count($goalRows);

        foreach ($items as $it) {
            $chapterId = (int) $it['chapter_id'];
            $ch = $proposal['chapters'][$it['sequence'] - 1];
            $codes = (array) ($ch['competency_codes'] ?? []);
            $compIds = [];
            foreach ($codes as $code) {
                $stats['competency_links_expected']++;
                if (isset($compRows[$code][$chapterId])) {
                    $stats['competency_links_existing']++;
                    $compIds[] = $compRows[$code][$chapterId];
                    continue;
                }
                if ($it['status'] === 'matched' && !$fillExisting) {
                    // The chapter already has its own outcome mapping; the PDF's differing citation is reported, not merged in.
                    $stats['competency_links_missing_on_existing_chapters'][] = ['chapter_id' => $chapterId, 'chapter' => $it['name'], 'code' => $code];
                    continue;
                }
                $desc = $defs[$code]['description'] ?? null;
                if ($desc === null && isset($compRows[$code])) {
                    $desc = DB::table('lms_learning_outcomes')->where('id', array_values($compRows[$code])[0])->value('description');
                }
                $goalCode = $defs[$code]['goal_code'] ?? 'CG' . explode('.', substr($code, 1))[0];
                $parent = $goalId($goalCode);
                if ($desc === null || $parent === null) {
                    $stats['competency_links_unresolved'][] = ['chapter' => $it['name'], 'code' => $code, 'reason' => $desc === null ? 'no description in the PDF or the database' : 'goal ' . $goalCode . ' not found'];
                    continue;
                }
                $id = $this->insert('lms_learning_outcomes', [
                    'extraction_id' => $extractionId, 'curriculum_id' => $curriculumId, 'standard_id' => $std, 'subject_id' => $sub,
                    'chapter_id' => $chapterId, 'parent_id' => $parent, 'code' => 'C ' . substr($code, 1), 'type' => 'competency',
                    'description' => $desc, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $compRows[$code][$chapterId] = $id;
                $compIds[] = $id;
                $stats['competency_links_created']++;
            }

            $haveLo = $loByChapter[$chapterId] ?? 0;
            $stats['learning_outcomes_existing_rows'] += $haveLo;
            $bullets = (array) ($ch['outcomes'] ?? []);
            if ($haveLo === 0 && $bullets !== [] && ($it['status'] !== 'matched' || $fillExisting)) {
                if (count($compIds) === 1) {
                    $n = 0;
                    $code = array_values(array_filter($codes, fn ($c) => isset($compRows[$c][$chapterId]) && $compRows[$c][$chapterId] === $compIds[0]))[0] ?? '';
                    foreach ($bullets as $b) {
                        $n++;
                        $this->insert('lms_learning_outcomes', [
                            'extraction_id' => $extractionId, 'curriculum_id' => $curriculumId, 'standard_id' => $std, 'subject_id' => $sub,
                            'chapter_id' => $chapterId, 'parent_id' => $compIds[0], 'code' => 'C ' . substr($code, 1) . '-LO-' . $n,
                            'type' => 'learning_outcome', 'description' => $b, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $stats['learning_outcomes_created']++;
                    }
                } else {
                    // The PDF lists none or several competencies and one block of outcomes; which outcome belongs to which
                    // competency is not stated, so none is attached to a guess. The outcomes are still the chapter's own, so they
                    // are stored on the chapter, under the one goal the chapter cites (directly or through its competencies) when
                    // there is exactly one, otherwise with no parent.
                    $goalsCited = [];
                    foreach ((array) ($ch['goal_codes'] ?? []) as $g) {
                        $goalsCited[$g] = true;
                    }
                    foreach ($codes as $code) {
                        $goalsCited[$defs[$code]['goal_code'] ?? 'CG' . explode('.', substr($code, 1))[0]] = true;
                    }
                    $parent = count($goalsCited) === 1 ? $goalId((string) array_key_first($goalsCited)) : null;
                    $n = 0;
                    foreach ($bullets as $b) {
                        $n++;
                        $key = $chapterId . '|' . $this->norm((string) $b);
                        if (isset($haveDesc[$key])) {
                            continue; // already stored: a second run must not duplicate it
                        }
                        $this->insert('lms_learning_outcomes', [
                            'extraction_id' => $extractionId, 'curriculum_id' => $curriculumId, 'standard_id' => $std, 'subject_id' => $sub,
                            'chapter_id' => $chapterId, 'parent_id' => $parent, 'code' => 'LO-' . $it['sequence'] . '-' . $n,
                            'type' => 'learning_outcome', 'description' => $b, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $haveDesc[$key] = true;
                        $stats['learning_outcomes_created']++;
                        $stats['learning_outcomes_chapter_level']++;
                    }
                }
            }
        }

        $cited = [];
        foreach ($items as $it) {
            foreach ((array) $proposal['chapters'][$it['sequence'] - 1]['competency_codes'] as $c) {
                $cited[(int) $it['chapter_id']][$c] = true;
            }
        }
        foreach ($compRows as $code => $byChapter) {
            foreach ($byChapter as $chId => $_id) {
                if ($chId > 0 && isset($cited[$chId]) && !isset($cited[$chId][$code])) {
                    $stats['db_competencies_not_cited_by_pdf'][] = ['chapter_id' => $chId, 'code' => $code];
                }
            }
        }
        $stats['rows_after'] = $stats['rows_before'] + $stats['goals_created'] + $stats['competency_links_created'] + $stats['learning_outcomes_created'];

        return $stats;
    }

    // ---------------------------------------------------------------- textbook status

    /** @return array<string,mixed> */
    private function textbookStatus(int $tenant, int $stdId, int $subjectId, array $items): array
    {
        $ids = array_values(array_filter(array_column($items, 'chapter_id'), fn ($i) => $i > 0));
        $withText = $ids === [] ? 0 : DB::table('document_extractions')->where('document_type', 'Chapter')->where('sub_institute_id', $tenant)->whereIn('chapter_id', $ids)->distinct()->count('chapter_id');
        $withConcepts = $ids === [] ? 0 : DB::table('lms_concept')->whereIn('chapter_id', $ids)->distinct()->count('chapter_id');

        return [
            'status' => $withText === 0 ? 'pending' : ($withText < count($items) ? 'partial' : 'available'),
            'chapters_with_textbook_extraction' => $withText,
            'chapters_with_concepts' => $withConcepts,
            'note' => $withText === 0 ? 'No textbook extraction is linked to these chapters yet; topics and concepts from the textbook are pending.' : null,
        ];
    }

    // ---------------------------------------------------------------- subject alignment

    /**
     * Move the rows that hang off one chapter to the new subject, in step with the chapter itself.
     *
     * Dependent tables are discovered, not listed: any base table with id, chapter_id and subject_id columns
     * (concepts, questions, classroom content, catalogue tasks, outcomes, extraction rows and whatever is added
     * later). Only rows that carry the chapter's OLD subject are moved, inside the same tenant and standard where
     * the table has those columns, so a row that was already on another subject keeps its value. Log, history and
     * audit tables are left alone. Tables with a chapter_id but no subject_id need nothing.
     *
     * @return array<string,int> rows per table that move (preview) or moved (write)
     */
    private function realignDependents(int $chapterId, int $from, int $to, int $standardId, int $tenantId): array
    {
        $out = [];
        foreach ($this->dependentTables() as $table => $cols) {
            $q = DB::table($table)->where('chapter_id', $chapterId)->where('subject_id', $from);
            if (in_array('standard_id', $cols, true)) {
                $q->where('standard_id', $standardId);
            }
            if (in_array('sub_institute_id', $cols, true)) {
                $q->where('sub_institute_id', $tenantId);
            }
            $ids = $q->pluck('id')->map(fn ($i) => (int) $i)->all();
            if ($ids === []) {
                continue;
            }
            $out[$table] = count($ids);
            $this->dependentRows[$table] = ($this->dependentRows[$table] ?? 0) + count($ids);
            if ($this->write) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    $set = ['subject_id' => $to];
                    if (in_array('updated_at', $cols, true)) {
                        $set['updated_at'] = now();
                    }
                    DB::table($table)->whereIn('id', $chunk)->where('subject_id', $from)->update($set);
                }
                $this->journalAdd($table, $from, $to, ...$ids);
            }
        }

        return $out;
    }

    private function journalAdd(string $table, int $from, int $to, int ...$ids): void
    {
        if (!$this->write) {
            return;
        }
        $key = "$table|$from|$to";
        $this->journal[$key] ??= ['table' => $table, 'from' => $from, 'to' => $to, 'ids' => []];
        array_push($this->journal[$key]['ids'], ...$ids);
    }

    /** @return array<string,list<string>> table => its column names, for tables that can hold chapter rows with a subject */
    private function dependentTables(): array
    {
        if ($this->dependentTables !== null) {
            return $this->dependentTables;
        }
        $rows = DB::select(
            "select c.table_name as t, c.column_name as c
               from information_schema.columns c
               join information_schema.tables x on x.table_schema = c.table_schema and x.table_name = c.table_name and x.table_type = 'BASE TABLE'
              where c.table_schema = database()
                and c.table_name in (select table_name from information_schema.columns where table_schema = database() and column_name = 'chapter_id')
                and c.table_name in (select table_name from information_schema.columns where table_schema = database() and column_name = 'subject_id')
                and c.table_name in (select table_name from information_schema.columns where table_schema = database() and column_name = 'id')"
        );
        $tables = [];
        foreach ($rows as $r) {
            $tables[$r->t][] = $r->c;
        }
        unset($tables['chapter_master']);
        foreach (array_keys($tables) as $t) {
            if (preg_match('/(^|_)(logs?|history|audits?|failed_jobs|jobs|backup|bak|archive)(_|$)/i', $t)) {
                unset($tables[$t]);
            }
        }
        ksort($tables);

        return $this->dependentTables = $tables;
    }

    /**
     * Undo a subject alignment from its journal. A row is only restored if it still carries the subject the
     * alignment gave it, so later edits are never overwritten. Runs in one transaction.
     *
     * @param list<array{table:string,from:int,to:int,ids:list<int>}> $journal
     * @return array<string,int> rows restored per table
     */
    public function undoAlignment(array $journal): array
    {
        $restored = [];
        DB::transaction(function () use ($journal, &$restored) {
            foreach ($journal as $e) {
                foreach (array_chunk($e['ids'], 500) as $chunk) {
                    $n = DB::table($e['table'])->whereIn('id', $chunk)->where('subject_id', $e['to'])->update(['subject_id' => $e['from']]);
                    $restored[$e['table']] = ($restored[$e['table']] ?? 0) + $n;
                }
            }
        });

        return $restored;
    }

    // ---------------------------------------------------------------- helpers

    private function insert(string $table, array $data): int
    {
        if (!$this->write) {
            return --$this->fakeId;
        }

        return (int) DB::table($table)->insertGetId($data);
    }

    private function update(string $table, int $id, array $data): void
    {
        if ($this->write) {
            DB::table($table)->where('id', $id)->update($data);
        }
    }

    /** @param string $a normalised @param string $b normalised */
    private function sameName(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $short = strlen($a) <= strlen($b) ? $a : $b;
        $long = $short === $a ? $b : $a;
        if (strlen($short) >= 8 && str_contains($long, $short)) {
            return true;
        }
        similar_text($a, $b, $pct);

        return $pct >= 85;
    }

    private function norm(string $s): string
    {
        $s = mb_strtolower(str_replace(['’', '‘', '´'], "'", $s));

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $s) ?? $s;
    }

    private function standardNumber(string $name): ?int
    {
        $name = trim($name);
        if (preg_match('/^\d{1,2}$/', $name)) {
            return (int) $name;
        }
        if (preg_match('/(?:class|grade|std|standard)?\s*[-:]?\s*(\d{1,2})\b/i', $name, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/^[IVXL]{1,5}$/i', $name)) {
            $vals = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50];
            $t = 0;
            $p = 0;
            foreach (array_reverse(str_split(strtoupper($name))) as $c) {
                $v = $vals[$c];
                $t += $v < $p ? -$v : $v;
                $p = max($p, $v);
            }

            return $t;
        }

        return null;
    }

    private function acquireLock(string $key): bool
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }
        $got = DB::selectOne('select get_lock(?, 20) as l', [substr(sha1($key), 0, 32)]);
        if (!$got || (int) $got->l !== 1) {
            throw new CurriculumStoreException('Another approval for this curriculum is running; try again in a minute.');
        }

        return true;
    }

    private function releaseLock(string $key): void
    {
        try {
            DB::select('select release_lock(?)', [substr(sha1($key), 0, 32)]);
        } catch (Throwable) {
        }
    }
}
