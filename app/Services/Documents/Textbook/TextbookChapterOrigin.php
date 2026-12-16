<?php

namespace App\Services\Documents\Textbook;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chapter_master row a textbook chapter is stored under while it has no curriculum chapter.
 *
 * It is marked source_type = 'textbook' with the textbook and the chapter key it came from, so it is found again on the
 * next storing (no duplicate), left out of the curriculum chapter pickers, and can be told apart from a curriculum chapter.
 */
final class TextbookChapterOrigin
{
    public const TYPE = 'textbook';

    private static ?bool $supported = null;

    /** False until the migration that adds the origin columns has run; storing unmapped chapters needs them. */
    public static function supported(): bool
    {
        return self::$supported ??= Schema::hasTable('chapter_master') && Schema::hasColumn('chapter_master', 'source_type');
    }

    public static function forgetCache(): void
    {
        self::$supported = null;
    }

    /** @return array<string,array{id:int,name:string}> chapter key => its own chapter row */
    public static function forDocument(int $tenant, int $documentId): array
    {
        if (!self::supported()) {
            return [];
        }
        $out = [];
        foreach (DB::table('chapter_master')->where('sub_institute_id', $tenant)->where('source_type', self::TYPE)->where('source_document_id', $documentId)->orderBy('id')->get(['id', 'chapter_name', 'source_chapter_key']) as $r) {
            $out[(string) $r->source_chapter_key] ??= ['id' => (int) $r->id, 'name' => (string) $r->chapter_name];
        }

        return $out;
    }

    /**
     * The row for one chapter of a textbook, created on first use.
     *
     * @param array{standard_id:int,subject_id:int,syear:int} $target
     * @param array<string,mixed> $chapter review chapter (key, name, pages)
     */
    public static function ensure(int $tenant, int $documentId, array $target, array $chapter, ?int $userId): int
    {
        $key = (string) $chapter['key'];
        $have = self::forDocument($tenant, $documentId)[$key] ?? null;
        if ($have !== null) {
            return $have['id'];
        }
        $gradeId = DB::table('standard')->where('id', $target['standard_id'])->value('grade_id');
        $max = (int) DB::table('chapter_master')->where('sub_institute_id', $tenant)->where('standard_id', $target['standard_id'])->where('subject_id', $target['subject_id'])->max('sort_order');

        return (int) DB::table('chapter_master')->insertGetId([
            'syear' => $target['syear'],
            'sub_institute_id' => $tenant,
            'grade_id' => $gradeId,
            'standard_id' => $target['standard_id'],
            'subject_id' => $target['subject_id'],
            'chapter_name' => mb_substr((string) $chapter['name'], 0, 245),
            'availability' => 1,
            'show_hide' => 1,
            'sort_order' => $max + 1,
            'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now(),
            'source_type' => self::TYPE,
            'source_document_id' => $documentId,
            'source_chapter_key' => $key,
        ]);
    }
}
