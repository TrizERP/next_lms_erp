<?php

namespace App\Http\Controllers\api\lms;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SemanticIntelligenceApiController extends Controller
{
    /**
     * Column names holding large per-concept JSON blobs. Excluded from the
     * default `rows()` response (rows are ~400KB+ with these included) —
     * pass include_full=1 to opt in. `knowledge` is NOT in this list: it is
     * always returned (decoded), since callers need it by default.
     */
    private const BLOB_COLUMNS = [
        'full_intelegance_json',
        'full_intelligence_json',
        'ability',
        'skill',
        'competency',
        'prerequisites',
        'misconceptions',
        'real_world_applications',
        'pedagogy',
        'learning_objectives',
        'learning_outcomes',
        'assessment_blueprint',
        'assessment_rubrics',
    ];

    /**
     * Filtered, paginated listing of raw semantic_intelligence rows.
     * Supports sub_institute_id / subject_id / chapter_id / standard_id.
     * There is no concept_id column on this table — concepts live inside
     * the per-row JSON blob — so it is not offered as a filter here.
     */
    public function rows(Request $request): JsonResponse
    {
        try {
            $columns = array_diff(
                $this->tableColumns(),
                $request->boolean('include_full') ? [] : self::BLOB_COLUMNS
            );

            $query = DB::table('semantic_intelligence')
                ->select($columns)
                ->when($request->filled('sub_institute_id'), function ($q) use ($request) {
                    $q->where('sub_institute_id', $request->integer('sub_institute_id'));
                })
                ->when($request->filled('subject_id'), function ($q) use ($request) {
                    $q->where('subject_id', $request->integer('subject_id'));
                })
                ->when($request->filled('chapter_id'), function ($q) use ($request) {
                    $q->where('chapter_id', $request->integer('chapter_id'));
                })
                ->when($request->filled('standard_id'), function ($q) use ($request) {
                    $q->where('standard_id', $request->integer('standard_id'));
                })
                ->orderByDesc('id');

            $perPage = min(max((int) $request->input('per_page', 50), 1), 200);
            $paginated = $query->paginate($perPage);

            $items = collect($paginated->items())->map(function ($row) {
                $data = (array) $row;
                if (array_key_exists('knowledge', $data) && is_string($data['knowledge'])) {
                    $decoded = json_decode($data['knowledge'], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data['knowledge'] = $decoded;
                    }
                }
                return $data;
            })->values();

            return response()->json([
                'status' => true,
                'message' => 'SUCCESS',
                'data' => $items,
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'last_page' => $paginated->lastPage(),
                ],
            ], 200);
        } catch (Throwable $e) {
            Log::error('Semantic intelligence rows fetch failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Fetch failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function tableColumns(): array
    {
        return DB::getSchemaBuilder()->getColumnListing('semantic_intelligence');
    }

    public function index(): JsonResponse
    {
        try {
            $chapters = DB::table('document_extractions as d')
                ->select([
                    'd.id',
                    'd.document_tittle',
                    'd.subject_name',
                    'd.standard',
                    'd.syear',
                    'd.chapter_number',
                    'd.created_at',
                ])
                ->selectRaw('EXISTS(SELECT 1 FROM semantic_intelligence s WHERE s.extraction_id = d.id) as is_processed')
                ->whereRaw('LOWER(d.document_type) = ?', ['chapter'])
                ->orderByDesc('d.id')
                ->get()
                ->map(function ($row) {
                    $data = (array) $row;
                    $data['is_processed'] = (bool) $data['is_processed'];
                    return $data;
                })
                ->values();

            return response()->json([
                'status' => true,
                'message' => 'SUCCESS',
                'data' => $chapters,
            ], 200);
        } catch (Throwable $e) {
            Log::error('Semantic intelligence list failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Fetch failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function show(int $extractionId): JsonResponse
    {
        try {
            // Deployed schemas are not fully uniform: some have only the
            // misspelled legacy blob column, while newer installations may
            // also have full_intelligence_json. Never mention a column in SQL
            // unless this database actually has it.
            $columns = Schema::getColumnListing('semantic_intelligence');
            $blobColumns = array_values(array_intersect(
                ['full_intelegance_json', 'full_intelligence_json'],
                $columns
            ));
            $hasUpdatedAt = in_array('updated_at', $columns, true);
            $hasId = in_array('id', $columns, true);

            $orderedQuery = static function (string $foreignKey, int $id) use ($blobColumns, $hasUpdatedAt, $hasId) {
                $query = DB::table('semantic_intelligence as s')
                    ->leftJoin('document_extractions as d', 's.extraction_id', '=', 'd.id')
                    ->select('s.*', 'd.md_content')
                    ->where('s.' . $foreignKey, $id);

                if ($blobColumns !== []) {
                    $expressions = array_map(static fn ($column) => 'NULLIF(s.' . $column . ", '')", $blobColumns);
                    $query->orderByRaw('CASE WHEN COALESCE(' . implode(', ', $expressions) . ') IS NOT NULL THEN 0 ELSE 1 END');
                }
                if ($hasUpdatedAt) {
                    $query->orderByDesc('s.updated_at');
                }
                if ($hasId) {
                    $query->orderByDesc('s.id');
                }

                return $query;
            };

            // Course Master requests this endpoint with a chapter id. Prefer the
            // chapter-owned row and its newest populated blob; an extraction id
            // may numerically collide with another chapter id. Keep the historic
            // extraction-id lookup as a fallback for the document review screen.
            $rows = in_array('chapter_id', $columns, true)
                ? $orderedQuery('chapter_id', $extractionId)->get()
                : null;

            if ((!$rows || $rows->isEmpty()) && in_array('extraction_id', $columns, true)) {
                $rows = $orderedQuery('extraction_id', $extractionId)->get();
            }

            if (!$rows || $rows->isEmpty()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Semantic data not found',
                ], 404);
            }

            $row = $rows->first();
            $data = (array) $row;
            foreach ($blobColumns as $key) {
                if (array_key_exists($key, $data) && is_string($data[$key])) {
                    $decoded = json_decode($data[$key], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $data[$key] = $decoded;
                    }
                }
            }

            // Older textbook imports and AI generation can leave separate rows
            // for the same chapter. Return their concept entries together so a
            // valid extracted entry is not hidden by whichever row happened to
            // be selected first. Existing non-empty AI fields remain preferred;
            // missing fields are filled from the other row without a DB write.
            foreach ($blobColumns as $blobColumn) {
                if (!is_array($data[$blobColumn] ?? null)) {
                    continue;
                }
                $mergedBlob = $data[$blobColumn];
                $mergedEntries = array_values(array_filter((array) ($mergedBlob['concepts'] ?? []), 'is_array'));
                foreach ($rows->skip(1) as $otherRow) {
                    $otherData = (array) $otherRow;
                    $otherBlob = $otherData[$blobColumn] ?? null;
                    if (is_string($otherBlob)) {
                        $otherBlob = json_decode($otherBlob, true);
                    }
                    if (!is_array($otherBlob)) {
                        continue;
                    }
                    foreach ((array) ($otherBlob['concepts'] ?? []) as $otherEntry) {
                        if (!is_array($otherEntry)) {
                            continue;
                        }
                        $otherConcept = (array) ($otherEntry['concept'] ?? []);
                        $otherId = (string) ($otherConcept['concept_id'] ?? '');
                        $otherName = mb_strtolower(trim((string) ($otherConcept['concept_name'] ?? '')));
                        $matchIndex = null;
                        foreach ($mergedEntries as $index => $mergedEntry) {
                            $mergedConcept = (array) ($mergedEntry['concept'] ?? []);
                            $sameId = $otherId !== '' && (string) ($mergedConcept['concept_id'] ?? '') === $otherId;
                            $sameName = $otherName !== '' && mb_strtolower(trim((string) ($mergedConcept['concept_name'] ?? ''))) === $otherName;
                            if ($sameId || $sameName) {
                                $matchIndex = $index;
                                break;
                            }
                        }
                        if ($matchIndex === null) {
                            $mergedEntries[] = $otherEntry;
                        } else {
                            $mergedEntries[$matchIndex] = $this->mergeMissingValues($mergedEntries[$matchIndex], $otherEntry);
                        }
                    }
                    foreach ($otherBlob as $key => $value) {
                        if ($key !== 'concepts' && (!isset($mergedBlob[$key]) || $mergedBlob[$key] === '' || $mergedBlob[$key] === [])) {
                            $mergedBlob[$key] = $value;
                        }
                    }
                }
                $mergedBlob['concepts'] = $mergedEntries;
                $data[$blobColumn] = $mergedBlob;
            }

            return response()->json([
                'status' => true,
                'message' => 'SUCCESS',
                'data' => $data,
            ], 200);
        } catch (Throwable $e) {
            Log::error('Semantic intelligence result failed: ' . $e->getMessage(), [
                'extraction_id' => $extractionId,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Fetch failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /** Recursively fill absent or empty values while preserving existing content. */
    private function mergeMissingValues(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if (!array_key_exists($key, $existing) || $existing[$key] === null || $existing[$key] === '' || $existing[$key] === []) {
                $existing[$key] = $value;
                continue;
            }
            if (is_array($existing[$key]) && is_array($value) && !array_is_list($existing[$key]) && !array_is_list($value)) {
                $existing[$key] = $this->mergeMissingValues($existing[$key], $value);
            }
        }

        return $existing;
    }
}

