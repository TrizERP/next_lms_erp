<?php

namespace App\Services\VideoGeneration;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/**
 * The finished video could not be saved to the content library. The video itself is fine and kept (see DurableVideo), so the project fails at
 * the `store` stage and Retry runs the save step alone.
 */
class StoreException extends RuntimeException
{
    /** A message based on what the database actually said. The raw error goes to the log only: it can name tables and hosts. */
    public static function messageFor(Throwable $e): string
    {
        $code = '';
        $driver = null;
        $raw = $e->getMessage();
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            if ($t instanceof QueryException) {
                $code = (string) ($t->errorInfo[0] ?? $t->getCode());
                $driver = isset($t->errorInfo[1]) ? (int) $t->errorInfo[1] : null;
                $raw = $t->getMessage();
                break;
            }
            if ($t instanceof \PDOException) {
                $code = (string) ($t->errorInfo[0] ?? $t->getCode());
                $driver = isset($t->errorInfo[1]) ? (int) $t->errorInfo[1] : null;
                $raw = $t->getMessage();
                break;
            }
        }
        $kept = ' The finished video is kept on the server; Retry saves it again without rendering.';

        if ($code === '42S22' || $driver === 1054 || stripos($raw, 'video_data') !== false && stripos($raw, 'column') !== false) {
            return 'The database is not set up to hold videos yet (the content_master video_data column is missing). Ask an administrator to apply the video storage update.' . $kept;
        }
        if ($driver === 1153 || stripos($raw, 'max_allowed_packet') !== false || stripos($raw, 'packet bigger') !== false) {
            return 'The database refused the video because it is larger than its packet limit (max_allowed_packet). Ask an administrator to raise it.' . $kept;
        }
        if (in_array($driver, [2006, 2013, 2055], true) || stripos($raw, 'gone away') !== false || stripos($raw, 'lost connection') !== false) {
            return 'The connection to the database dropped while the video was being saved. Try again.' . $kept;
        }
        if (in_array($driver, [1114, 1030, 1021, 1041, 28], true) || stripos($raw, 'disk full') !== false || stripos($raw, 'no space left') !== false) {
            return 'The database server has no room left for the video. Ask an administrator to free space.' . $kept;
        }
        if (in_array($driver, [1205, 1213], true) || $code === '40001') {
            return 'The database was busy and gave up waiting while saving the video. Try again.' . $kept;
        }
        if ($e instanceof RuntimeException && !($e->getPrevious() instanceof Throwable)) {
            return mb_substr($e->getMessage(), 0, 300);
        }

        return 'The video could not be saved to the content library because of a database error.' . $kept;
    }
}
