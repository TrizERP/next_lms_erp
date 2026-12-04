<?php

namespace App\Services\ImageLibrary;

use App\Models\ImageLibrary\ImageTopicBrief;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Loads docs/image-library/briefs/std-<n>/*.csv into image_library_topic_briefs.
 *
 * The CSVs are the working copy a teacher reviews; the table is what the UI and harvester read. Re-running the import is
 * safe: a row a teacher has already APPROVED is left alone unless the caller forces it, so a regenerated draft can never
 * silently undo a review.
 *
 * Validation is the same the drafts passed: every list value must be in the controlled vocabulary, and the topic must
 * exist in topic_master (a brief for a topic that is not there would never be used).
 */
final class TopicBriefImporter
{
    private const COLUMNS = ['topic_id', 'chapter_id', 'subject_id', 'topic_name', 'concept_names', 'visual_terms', 'image_types', 'styles', 'avoid', 'hi_terms', 'gu_terms', 'priority'];

    /**
     * @return array{rows:int,created:int,updated:int,kept_approved:int,unknown_topic:array<int,int>,invalid:array<int,string>}
     */
    public function import(string $csvPath, int $standardId, int $tenant, bool $force = false, bool $dryRun = false): array
    {
        $handle = @fopen($csvPath, 'r');
        if ($handle === false) {
            throw new InvalidArgumentException("Cannot read {$csvPath}");
        }

        $header = fgetcsv($handle, 0, ',', '"', '\\');
        if ($header !== self::COLUMNS) {
            fclose($handle);
            throw new InvalidArgumentException(basename($csvPath) . ': header must be exactly ' . implode(',', self::COLUMNS));
        }

        $types = array_keys((array) config('image_library.image_types'));
        $styles = array_keys((array) config('image_library.styles'));
        $out = ['rows' => 0, 'created' => 0, 'updated' => 0, 'kept_approved' => 0, 'unknown_topic' => [], 'invalid' => []];
        $line = 1;

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $line++;
            if ($row === [null] || count($row) !== count(self::COLUMNS)) {
                continue;
            }
            $r = array_combine(self::COLUMNS, $row);
            $out['rows']++;
            $topicId = (int) $r['topic_id'];

            $imageTypes = $this->list($r['image_types']);
            $rowStyles = $this->list($r['styles']);
            if (array_diff($imageTypes, $types) || array_diff($rowStyles, $styles) || !in_array((int) $r['priority'], [1, 2, 3], true)) {
                $out['invalid'][] = basename($csvPath) . ":{$line} (topic {$topicId})";
                continue;
            }
            if (!DB::table('topic_master')->where('id', $topicId)->exists()) {
                $out['unknown_topic'][] = $topicId;
                continue;
            }

            $existing = ImageTopicBrief::query()->where('sub_institute_id', $tenant)->where('topic_id', $topicId)->first();
            if ($existing && $existing->review_status === ImageTopicBrief::REVIEW_APPROVED && !$force) {
                $out['kept_approved']++;
                continue;
            }

            $values = [
                'standard_id' => $standardId,
                'subject_id' => (int) $r['subject_id'],
                'chapter_id' => (int) $r['chapter_id'],
                'topic_name' => mb_substr($r['topic_name'], 0, 500),
                'concept_names' => $r['concept_names'] !== '' ? $r['concept_names'] : null,
                'visual_terms' => $this->list($r['visual_terms']),
                'image_types' => $imageTypes,
                'styles' => $rowStyles,
                'avoid' => $this->list($r['avoid']),
                'hi_terms' => $this->list($r['hi_terms']),
                'gu_terms' => $this->list($r['gu_terms']),
                'priority' => (int) $r['priority'],
                'source_file' => basename($csvPath),
            ];

            $existing ? $out['updated']++ : $out['created']++;
            if ($dryRun) {
                continue;
            }

            // A re-imported draft goes back to `draft`: its content just changed, so any earlier needs_change verdict no longer applies.
            ImageTopicBrief::updateOrCreate(
                ['sub_institute_id' => $tenant, 'topic_id' => $topicId],
                $values + ['review_status' => ImageTopicBrief::REVIEW_DRAFT],
            );
        }
        fclose($handle);

        return $out;
    }

    /** @return array<int,string> */
    private function list(string $cell): array
    {
        return array_values(array_filter(array_map('trim', explode('|', $cell)), 'strlen'));
    }
}
