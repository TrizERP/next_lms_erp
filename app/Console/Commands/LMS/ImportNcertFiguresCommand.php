<?php

namespace App\Console\Commands\LMS;

use App\Models\ImageLibrary\ImageAsset;
use App\Services\ImageLibrary\ImageIngestService;
use App\Services\ImageLibrary\LicenseGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import NCERT Class 10 chapter figures into the Image Library from a manifest built by docs/image-library/tools/ncert_manifest.py.
 *
 *   php artisan image-library:import-ncert <manifest.json>                 # dry run: shows what would be imported, writes nothing
 *   php artisan image-library:import-ncert <manifest.json> --apply --limit=2
 *   php artisan image-library:import-ncert <manifest.json> --apply
 *
 * THE RIGHTS POSITION, STATED PLAINLY. NCERT's published terms prohibit republication and use in digital content packages, and its
 * PDFs carry a "not to be republished" watermark that can appear across a cropped figure. The owner decided to include these
 * pictures anyway and accepted the exposure. So they enter as the PUBLISHER tier: deck use only (never video), credit required, files
 * kept private, status `candidate` (a person approves before anything is shown), and one switch hides them all without deleting a row
 * (IMAGE_LIBRARY_INCLUDE_PUBLISHER_TEXTBOOK). The watermark is NOT removed: it is the publisher's rights notice.
 *
 * WHAT IT RECORDS. Each figure's real caption, its printed figure number and the page it is printed on, and a credit that cites the
 * book ("(c) NCERT. Mathematics, Class X, Chapter 6 'Triangles', Figure 6.1 ..."). A figure whose caption names nothing but its number
 * gets NO alt text, so a reviewer has to write one before it can be approved.
 *
 * LINKS. Mathematics figures are linked to their chapter. Science figures are linked to standard and subject only: the Std 10 Science
 * chapter ids are shifted against their topics from chapter 1016 on (see docs/image-library/README.md), so a chapter id would link
 * a magnetism figure to "Our Environment". The chapter title is in the picture's keywords instead, where search finds it.
 *
 * SAFE TO REPEAT. A figure already imported (same source file) is skipped; the ingest door also refuses an identical picture.
 */
class ImportNcertFiguresCommand extends Command
{
    protected $signature = 'image-library:import-ncert
        {manifest : path to the manifest.json made by ncert_manifest.py}
        {--standard=43 : standard.id these chapters belong to}
        {--chapter= : only this chapter_id}
        {--limit= : import at most this many figures}
        {--min-short-edge=120 : skip a picture whose shorter side is smaller (px)}
        {--apply : actually import (default is a dry run)}';

    protected $description = 'Import NCERT Class 10 chapter figures (deck-only, candidate) from a manifest, with real captions and book citations';

    public function handle(ImageIngestService $ingest): int
    {
        $path = (string) $this->argument('manifest');
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($manifest) || !isset($manifest['figures'], $manifest['chapters'])) {
            $this->error('The manifest is missing or unreadable. Build it with docs/image-library/tools/ncert_manifest.py.');

            return self::FAILURE;
        }
        if (!config('image_library.include_publisher_textbook', true)) {
            $this->error('Publisher-textbook pictures are switched off (image_library.include_publisher_textbook), so none can be imported.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $standard = (int) $this->option('standard');
        $platform = (int) config('image_library.platform_tenant', 1);
        $minShort = (int) $this->option('min-short-edge');
        $actor = ['user_id' => null, 'sub_institute_id' => $platform];

        $this->info(($apply ? '' : '[dry run] ') . sprintf('%d figure(s) in the manifest, %d chapter(s).', count($manifest['figures']), count($manifest['chapters'])));

        $pdfUrls = [];
        $tally = ['imported' => 0, 'duplicate' => 0, 'already' => 0, 'too small' => 0, 'unreadable' => 0, 'refused' => 0];
        $perChapter = [];
        $done = 0;

        foreach ($manifest['figures'] as $figure) {
            $chapter = $manifest['chapters'][$figure['job']] ?? null;
            if ($chapter === null || ($this->option('chapter') && (int) $this->option('chapter') !== (int) $chapter['chapter_id'])) {
                continue;
            }
            if ($this->option('limit') && $done >= (int) $this->option('limit')) {
                break;
            }
            $label = sprintf('%s ch%d Fig %s', substr((string) $chapter['subject'], 0, 4), $chapter['chapter_number'], $figure['number']);
            $perChapter[$figure['job']] ??= ['label' => sprintf('%s ch%d %s', substr((string) $chapter['subject'], 0, 4), $chapter['chapter_number'], $chapter['title']), 'n' => 0];

            $sourceId = mb_substr($figure['job'] . '/' . $figure['file_name'], 0, 191);
            if (ImageAsset::withTrashed()->where('sub_institute_id', $platform)->where('source_system', 'ncert')->where('source_asset_id', $sourceId)->exists()) {
                $tally['already']++;
                continue;
            }
            $size = is_file($figure['file']) ? @getimagesize($figure['file']) : false;
            if ($size === false) {
                $tally['unreadable']++;
                $this->line("  {$label}: picture file unreadable, skipped");
                continue;
            }
            if (min($size[0], $size[1]) < $minShort) {
                $tally['too small']++;
                $this->line(sprintf('  %s: %dx%d is below the %d px short-edge minimum, skipped', $label, $size[0], $size[1], $minShort));
                continue;
            }

            $perChapter[$figure['job']]['n']++;
            $done++;
            if (!$apply) {
                $tally['imported']++;
                continue;
            }

            $pdfUrls[$chapter['chapter_id']] ??= (string) DB::table('document_extractions')
                ->where('standard_id', $standard)->where('document_type', 'Chapter')->where('chapter_id', $chapter['chapter_id'])->value('pdf_url');
            $meta = $this->meta($figure, $chapter, $standard, $sourceId, $pdfUrls[$chapter['chapter_id']]);

            try {
                $result = $ingest->ingest((string) file_get_contents($figure['file']), $meta, $actor);
            } catch (\Throwable $e) {
                $tally['refused']++;
                $this->line("  {$label}: not stored (" . mb_substr($e->getMessage(), 0, 80) . ')');
                continue;
            }

            if ($result['outcome'] === ImageIngestService::CREATED && $result['asset']) {
                // The ingest door builds a generic credit from title and licence. For a textbook figure the credit that helps is the citation.
                $result['asset']->provenance?->update(['attribution_text' => $this->citation($figure, $chapter)]);
                $tally['imported']++;
                $this->line(sprintf('  #%d %s%s', $result['asset']->id, $label, $result['asset']->alt_text ? '' : ' (no alt text: a reviewer must write one)'));
            } elseif ($result['outcome'] === ImageIngestService::DUPLICATE) {
                $tally['duplicate']++;
            } else {
                $tally['refused']++;
                $this->line("  {$label}: refused ({$result['reason']})");
            }
        }

        $this->newLine();
        foreach ($perChapter as $row) {
            $this->line(sprintf('  %-48s %d', $row['label'], $row['n']));
        }
        $this->info(sprintf(
            '%s%d imported, %d identical to one already stored, %d already imported earlier, %d too small, %d unreadable, %d refused.',
            $apply ? '' : '[dry run] would import: ', $tally['imported'], $tally['duplicate'], $tally['already'], $tally['too small'], $tally['unreadable'], $tally['refused'],
        ));
        $gaps = array_filter(array_map(fn ($c) => $c['missing'] ? sprintf('%s ch%d: %s', substr((string) $c['subject'], 0, 4), $c['chapter_number'], implode(', ', $c['missing'])) : null, $manifest['chapters']));
        if ($gaps !== []) {
            $this->line('Printed in the book but not recovered by the extractor (not imported): ' . implode(' | ', $gaps));
        }
        if (!$apply) {
            $this->line('Nothing was written. Add --apply to import.');
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string,mixed> $figure
     * @param array<string,mixed> $chapter
     *
     * @return array<string,mixed>
     */
    private function meta(array $figure, array $chapter, int $standard, string $sourceId, string $pdfUrl): array
    {
        $number = (string) $figure['number'];
        $description = trim((string) $figure['description']);
        $subject = (string) $chapter['subject'];
        $isScience = (int) $chapter['subject_id'] === 3975;

        $title = ($description !== '' ? "Fig. {$number} {$description}" : "Fig. {$number}") . " - {$chapter['title']} (NCERT Class 10 {$subject})";

        return [
            'title' => mb_substr($title, 0, 255),
            'caption' => $description !== '' ? mb_substr($description, 0, 255) : null,
            // Only a real description is used as alt text. A bare "Fig. 6.1" says nothing a screen reader could use, so it is left
            // empty and the reviewer has to write one before approving.
            'alt_text' => $description !== '' ? mb_substr($description, 0, 500) : null,
            'keywords_en' => array_values(array_unique([$chapter['title'], $subject, 'NCERT', 'Class 10', "Figure {$number}", "Fig. {$number}"])),
            'long_description' => sprintf(
                'Figure %s on page %d of the NCERT Class 10 %s chapter %d, "%s" (chapter PDF). Cropped from the PDF: the publisher\'s page watermark may show across the picture%s.',
                $number, (int) $figure['page'], $subject, (int) $chapter['chapter_number'], $chapter['title'],
                $description !== '' ? '. Printed caption: ' . $description : '',
            ),
            'source_system' => 'ncert',
            'source_asset_id' => $sourceId,
            // The public chapter PDF at the page the caption is printed on, when the chapter has one.
            'source_url' => str_starts_with($pdfUrl, 'https://') ? $pdfUrl . '#page=' . (int) $figure['page'] : null,
            'creator' => 'NCERT',
            'license_code' => LicenseGate::PUBLISHER_TEXTBOOK_LABEL,
            'visibility' => ImageAsset::VISIBILITY_PLATFORM,
            'label_langs' => ['en'],
            'alignment_source' => 'import',
            'alignments' => [$isScience
                ? ['board' => 'CBSE', 'standard_id' => $standard, 'subject_id' => (int) $chapter['subject_id']]
                : ['board' => 'CBSE', 'standard_id' => $standard, 'subject_id' => (int) $chapter['subject_id'], 'chapter_id' => (int) $chapter['chapter_id']]],
        ];
    }

    /** @param array<string,mixed> $figure @param array<string,mixed> $chapter */
    private function citation(array $figure, array $chapter): string
    {
        return sprintf(
            '(c) NCERT. %s, Class X, Chapter %d "%s", Figure %s (page %d of the chapter PDF).',
            $chapter['subject'], (int) $chapter['chapter_number'], $chapter['title'], $figure['number'], (int) $figure['page'],
        );
    }
}
