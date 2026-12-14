<?php

namespace App\Services\VideoGeneration;

use App\Services\CoursePresentation\SourceLoader;
use RuntimeException;

/**
 * A chapter read from an exported content bundle on disk (content_bundles/std-N/subject/chapter) instead of from the database, in the shape the
 * planner expects from SourceLoader. It lets a sample be planned and rendered with no database at all: the bundle is read-only files.
 *
 * The bundle has no learning-outcome codes of its own, so its learning objectives stand in as outcomes (LO1, LO2, ...), and its concept ids are
 * the concepts' positions (1-based) because the export keeps only names.
 */
class BundleSource extends SourceLoader
{
    /** @var array<string,mixed>|null */
    private ?array $manifest = null;

    public function __construct(private readonly string $dir)
    {
        if (!is_file(rtrim($dir, '/\\') . '/manifest.json')) {
            throw new RuntimeException('No content bundle at ' . $dir . '.');
        }
    }

    public static function defaultDir(): string
    {
        return base_path('content_bundles/std-8/mathematics/rational-numbers');
    }

    /** @return array<string,mixed> the chapter row the planner reads (SourceLoader::chapter shape) */
    public function chapter(int $chapterId = 0, int $tenantId = 0): ?array
    {
        $m = $this->manifest();

        return [
            'id' => (int) $m['chapter_id'], 'chapter_name' => (string) $m['chapter_name'], 'standard_id' => (int) $m['standard_id'], 'subject_id' => (int) $m['subject_id'],
            'sub_institute_id' => (int) $m['sub_institute_id'], 'extraction_id' => null, 'standard_name' => (string) $m['standard_name'], 'subject_name' => (string) $m['subject_name'],
        ];
    }

    /** @return array<string,mixed> */
    public function load(array $chapter): array
    {
        $m = $this->manifest();
        $intel = $this->json('intelligence.json');
        $topicsFile = $this->json('topics.json');
        $conceptNames = $this->json('concepts.json');

        // Page markers and image links are noise to the planner (and the images point at a machine that is not here).
        $text = (string) @file_get_contents($this->dir . '/chapter.md');
        $text = (string) preg_replace(['/^!\[[^\]]*\]\([^)]*\)\s*$/m', '/^## Page \d+\s*$/m'], '', $text);

        $topicIdByName = [];
        foreach ($intel as $e) {
            $topicIdByName[(string) ($e['topic_name'] ?? '')] = (int) ($e['topic_id'] ?? 0);
        }
        $topics = [];
        foreach ($topicsFile as $i => $t) {
            $topics[] = ['id' => $topicIdByName[(string) $t['topic']] ?? (9000 + $i), 'name' => (string) $t['topic'], 'description' => (string) ($t['description'] ?? '')];
        }
        $entryByName = [];
        foreach ($intel as $e) {
            $entryByName[(string) ($e['concept']['concept_name'] ?? '')] = $e;
        }
        $concepts = [];
        foreach (array_values($conceptNames) as $i => $name) {
            $e = $entryByName[$name] ?? [];
            $concepts[] = ['id' => $i + 1, 'name' => (string) $name, 'description' => '', 'definition' => (string) ($e['concept']['definition'] ?? ''), 'topic_id' => (int) ($e['topic_id'] ?? 0)];
        }
        $outcomes = [];
        foreach (array_values(array_filter(array_map('trim', explode("\n", (string) ($m['learning_objective'] ?? ''))))) as $i => $line) {
            $outcomes[] = ['id' => $i + 1, 'curriculum_id' => 1, 'code' => 'LO' . ($i + 1), 'description' => $line];
        }

        return [
            'textbook' => [['id' => 1, 'md_content' => trim($text)]],
            'outcomes' => $outcomes,
            'curricula' => [['id' => 1, 'extraction_id' => null, 'sub_institute_id' => (int) $m['sub_institute_id'], 'standard_id' => (int) $m['standard_id'], 'subject_id' => (int) $m['subject_id'], 'curriculum_name' => (string) ($m['framework'] ?? ''), 'status' => 'active']],
            'curriculum_docs' => [],
            'semantic' => [['id' => 1, 'full_intelegance_json' => json_encode(['concepts' => $intel], JSON_UNESCAPED_UNICODE)]],
            'concepts' => $concepts,
            'topics' => $topics,
            'projection_rows' => 0,
            'content' => [],
            'prayogshala' => [],
            'bundle' => ['found' => false, 'ok' => null, 'errors' => [], 'teaching_method' => null],
        ];
    }

    /** @return array<string,mixed> */
    private function manifest(): array
    {
        return $this->manifest ??= $this->json('manifest.json');
    }

    /** @return array<mixed> */
    private function json(string $file): array
    {
        $decoded = json_decode((string) @file_get_contents(rtrim($this->dir, '/\\') . '/' . $file), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('The bundle file ' . $file . ' is missing or not valid JSON.');
        }

        return $decoded;
    }
}
