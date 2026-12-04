<?php

namespace App\Console\Commands\LMS;

use App\Services\ImageLibrary\TopicBriefImporter;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Load the reviewed image-keyword briefs (docs/image-library/briefs/std-<n>/*.csv) into image_library_topic_briefs.
 *
 *   php artisan image-library:import-briefs docs/image-library/briefs/std-10 --standard=43 --dry-run
 *   php artisan image-library:import-briefs docs/image-library/briefs/std-10 --standard=43
 *
 * Safe to re-run: briefs a teacher has approved are kept unless --force is given.
 */
class ImportImageLibraryBriefsCommand extends Command
{
    protected $signature = 'image-library:import-briefs
        {dir : directory holding the subject CSV files}
        {--standard= : standard.id the files belong to (e.g. 43 for Std 10)}
        {--tenant=1 : sub_institute_id that owns the curriculum}
        {--force : overwrite briefs that are already approved}
        {--dry-run : validate and count, write nothing}';

    protected $description = 'Import the reviewed image keyword briefs for a standard into the Image Library';

    public function handle(TopicBriefImporter $importer): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/\\');
        $standard = (int) $this->option('standard');
        if ($standard <= 0) {
            $this->error('--standard is required: the standard.id these briefs belong to.');

            return self::FAILURE;
        }

        $files = glob($dir . '/*.csv') ?: [];
        if ($files === []) {
            $this->error("No CSV files in {$dir}");

            return self::FAILURE;
        }

        $totals = ['rows' => 0, 'created' => 0, 'updated' => 0, 'kept_approved' => 0];
        $problems = false;

        foreach ($files as $file) {
            try {
                $r = $importer->import($file, $standard, (int) $this->option('tenant'), (bool) $this->option('force'), (bool) $this->option('dry-run'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());
                $problems = true;
                continue;
            }

            foreach (array_keys($totals) as $k) {
                $totals[$k] += $r[$k];
            }
            $this->line(sprintf('%-46s %3d rows: %d new, %d updated, %d approved kept', basename($file), $r['rows'], $r['created'], $r['updated'], $r['kept_approved']));
            foreach ($r['unknown_topic'] as $id) {
                $this->warn("  topic {$id} is not in topic_master: skipped");
                $problems = true;
            }
            foreach ($r['invalid'] as $where) {
                $this->warn("  invalid row {$where}: skipped");
                $problems = true;
            }
        }

        $this->newLine();
        $this->info(sprintf('%s%d rows: %d new, %d updated, %d approved briefs kept.', $this->option('dry-run') ? '[dry run] ' : '', $totals['rows'], $totals['created'], $totals['updated'], $totals['kept_approved']));

        return $problems ? self::FAILURE : self::SUCCESS;
    }
}
