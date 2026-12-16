<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Version stamp for the Course Master chapter list (GET lms/new_chapter_master), which is cached for an hour per page.
 *
 * The cache key carries this version, so anything that writes chapters, topics or concepts for a school, standard and
 * subject calls bump() and the next request builds a fresh response: a topic stored by the textbook pipeline shows in
 * Course Master at once instead of up to an hour later. No key is enumerated or deleted; old entries just expire.
 */
final class ChapterMasterCache
{
    /** Scope version and global version, joined: either one changing makes a new cache key. */
    public static function version(int $subInstituteId, int $standardId, int $subjectId): string
    {
        try {
            return (int) Cache::get(self::key($subInstituteId, $standardId, $subjectId), 1) . '-' . (int) Cache::get(self::GLOBAL_KEY, 1);
        } catch (Throwable) {
            return '1-1';
        }
    }

    /**
     * Tables whose rows Course Master lists. A write to any of them, from any code path (the textbook pipeline, the legacy
     * controllers, imports, console commands, raw SQL), invalidates every cached chapter list once it is committed. The
     * scoped bump() is still called by the pipelines that know their standard and subject; this is the net under all the
     * paths that do not.
     */
    private const WATCHED = ['chapter_master', 'topic_master', 'lms_concept', 'semantic_intelligence'];
    private const GLOBAL_KEY = 'chapters_ver_all';

    public static function writesCourseData(string $sql): bool
    {
        return preg_match('/^\s*(insert\s+(ignore\s+)?into|replace\s+into|update(\s+low_priority)?(\s+ignore)?|delete(\s+quick)?(\s+ignore)?\s+from)\s+[`"\[]?(?:\w+[`"\]]?\.[`"\[]?)?(' . implode('|', self::WATCHED) . ')[`"\]]?(\s|$|\()/i', $sql) === 1;
    }

    /** Called for every executed query; cheap for anything that is not a write to a watched table. */
    public static function noteQuery(string $sql): void
    {
        if (!self::writesCourseData($sql)) {
            return;
        }
        // No "already queued" flag: a rolled-back transaction discards the callback, and a flag would then stay set for the life of a worker and silence every later write.
        // After the commit: a reader that rebuilds the list between the write and the commit would cache the OLD rows under the new key.
        \Illuminate\Support\Facades\DB::afterCommit(function () {
            self::bumpAll();
        });
    }

    public static function bumpAll(): void
    {
        try {
            Cache::forever(self::GLOBAL_KEY, (int) (microtime(true) * 1000));
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function bump(int $subInstituteId, int $standardId, int $subjectId): void
    {
        try {
            // A time-based value cannot go backwards or collide, unlike a counter that a cache flush resets to 1.
            Cache::forever(self::key($subInstituteId, $standardId, $subjectId), (int) (microtime(true) * 1000));
        } catch (Throwable $e) {
            // The store itself succeeded; a cache that cannot be written only means the old copy lives out its hour.
            report($e);
        }
    }

    private static function key(int $subInstituteId, int $standardId, int $subjectId): string
    {
        return "chapters_ver_{$subInstituteId}_{$standardId}_{$subjectId}";
    }
}
