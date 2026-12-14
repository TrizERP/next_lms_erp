<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs a database migration an agent wrote, only after an administrator has seen it and confirmed.
 *
 * A migration is the one change that touches the shared database, so this is stricter than a code change: it is switched off
 * unless AI_DEV_PILOT_MIGRATE (and AI_DEV_PILOT_LIVE_APPLY) are on; it only accepts ADDITIVE migrations (Schema::create of a
 * table that does not exist, or Schema::table that adds columns that do not exist); anything that drops, renames, changes,
 * truncates or writes rows, or runs raw SQL in up(), is refused and has to be done by hand. The structure of each affected table
 * is saved first, the migration file is written to database/migrations, and `migrate --path` runs that one file only.
 */
final class MigrationApplyService
{
    private const FILE = '/^database\/migrations\/\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]{3,100}\.php$/';

    public function __construct(private readonly DevPilotPolicy $policy, private readonly LiveApplyService $live)
    {
    }

    /** @return array<string, mixed> */
    public function migrations(McpRequestContext $scope, int $requirementId): array
    {
        [, $ws, $seed] = $this->live->open($scope, $requirementId);
        $liveRoot = $this->live->liveRoot();
        $rows = [];
        foreach ($ws->tree() as $entry) {
            $path = $entry['path'];
            if (! str_starts_with($path, 'database/migrations/') || is_file($seed . '/' . $path)) {
                continue;
            }
            $src = $ws->read($path);
            [$tables, $columns, $reason] = $this->inspect($path, $src, is_file($liveRoot . '/' . $path));
            $rows[] = ['path' => $path, 'tables' => $tables, 'columns' => $columns, 'blocked' => $reason !== null, 'reason' => $reason, 'source' => mb_substr($src, 0, 20000)];
        }

        return [
            'enabled' => $this->policy->migrateEnabled() && $this->policy->liveApplyEnabled(),
            'warning' => 'This changes the shared database. Only additive changes are run; the structure of each affected table is saved first.',
            'migrations' => $rows,
        ];
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<string, mixed>
     */
    public function apply(McpRequestContext $scope, int $requirementId, array $paths): array
    {
        if (! $this->policy->migrateEnabled() || ! $this->policy->liveApplyEnabled()) {
            throw WorkException::conflict('Running migrations from here is switched off for this installation (AI_DEV_PILOT_MIGRATE and AI_DEV_PILOT_LIVE_APPLY).');
        }
        $report = $this->migrations($scope, $requirementId);
        $by = [];
        foreach ($report['migrations'] as $m) {
            $by[$m['path']] = $m;
        }
        $paths = array_values(array_unique(array_map('strval', $paths)));
        if ($paths === []) {
            throw WorkException::invalid('Choose at least one migration.');
        }
        foreach ($paths as $p) {
            if (! isset($by[$p])) {
                throw WorkException::invalid("{$p} is not a migration of this requirement.");
            }
            if ($by[$p]['blocked']) {
                throw WorkException::invalid("{$p} cannot be run: {$by[$p]['reason']}");
            }
        }

        [$requirement, $ws] = $this->live->open($scope, $requirementId);
        $liveRoot = $this->live->liveRoot();
        $backup = storage_path('app/dev-live-backups/' . $requirement->reference . '-schema-' . date('Ymd-His'));
        @mkdir($backup, 0775, true);

        $ran = [];
        foreach ($paths as $p) {
            foreach ($by[$p]['tables'] as $t) {
                if (Schema::hasTable($t)) {
                    $create = DB::select('SHOW CREATE TABLE `' . str_replace('`', '', $t) . '`');
                    file_put_contents($backup . '/' . $t . '.sql', (string) (((array) ($create[0] ?? []))['Create Table'] ?? ''));
                }
            }
            $target = $liveRoot . '/' . $p;
            @mkdir(dirname($target), 0775, true);
            if (file_put_contents($target, $ws->read($p)) === false) {
                throw WorkException::conflict("Could not write {$p}.");
            }
            try {
                Artisan::call('migrate', ['--path' => $p, '--force' => true, '--no-interaction' => true]);
            } catch (Throwable $e) {
                @unlink($target);
                $ws->audit()->record('dev_pilot.migration.failed', ['file' => basename($p), 'user' => $scope->userId]);
                throw WorkException::conflict('The migration failed and its file was removed. Check the database before trying again.');
            }
            $ran[] = ['path' => $p, 'output' => trim(Artisan::output())];
        }
        $ws->audit()->record('dev_pilot.migration.applied', ['files' => $paths, 'backup' => basename($backup), 'user' => $scope->userId]);

        return [
            'ran' => $ran,
            'backup' => basename($backup),
            'undo_hint' => 'Table structures before the change are in storage/app/dev-live-backups/' . basename($backup) . '. To undo: php artisan migrate:rollback --path=' . $paths[0] . ' --force',
        ];
    }

    /** @return array{0: array<int, string>, 1: array<int, string>, 2: ?string} tables, columns, reason it is refused */
    private function inspect(string $path, string $src, bool $alreadyLive): array
    {
        if (preg_match(self::FILE, $path) !== 1) {
            return [[], [], 'The file name must look like 2026_12_14_000001_add_x_to_y_table.php.'];
        }
        if ($alreadyLive) {
            return [[], [], 'A migration with this name already exists in the live application.'];
        }
        $up = $this->upBody($src);
        if ($up === null) {
            return [[], [], 'No up() method was found.'];
        }
        if (preg_match('/->(drop\w*|rename\w*|change|dropIfExists)\s*\(|Schema::(drop\w*|rename)\b|truncate|DB::(statement|unprepared|raw|table|select|insert|update|delete)|\b(DELETE\s+FROM|UPDATE\s+\w+\s+SET|DROP\s|ALTER\s)|\b(exec|shell_exec|system|passthru|eval|file_put_contents|unlink)\s*\(/i', $up) === 1) {
            return [[], [], 'It does more than add columns or tables (drop, rename, change, raw SQL or data writes are not run from here). Make this change by hand.'];
        }
        preg_match_all('/Schema::(create|table)\(\s*[\'"]([a-z0-9_]+)[\'"]/', $up, $m, PREG_SET_ORDER);
        if ($m === []) {
            return [[], [], 'It does not create a table or add columns.'];
        }
        $tables = [];
        $columns = [];
        foreach ($m as [, $kind, $table]) {
            $tables[] = $table;
            $exists = Schema::hasTable($table);
            if ($kind === 'create' && $exists) {
                return [$tables, [], "The table {$table} already exists."];
            }
            if ($kind === 'table' && ! $exists) {
                return [$tables, [], "The table {$table} does not exist."];
            }
        }
        if (preg_match_all('/\$\w+->(?!index|unique|primary|foreign|dropForeign)(\w+)\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/', $up, $c, PREG_SET_ORDER)) {
            foreach ($c as [, , $col]) {
                $columns[] = $col;
            }
        }
        foreach ($m as [, $kind, $table]) {
            if ($kind === 'table') {
                foreach ($columns as $col) {
                    if (Schema::hasColumn($table, $col)) {
                        return [array_values(array_unique($tables)), $columns, "The column {$col} already exists in {$table}."];
                    }
                }
            }
        }

        return [array_values(array_unique($tables)), array_values(array_unique($columns)), null];
    }

    /** The body of up(), found by brace matching, so a down() that drops what up() added is not mistaken for a destructive change. */
    private function upBody(string $src): ?string
    {
        if (preg_match('/function\s+up\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{/', $src, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $i = $m[0][1] + strlen($m[0][0]);
        $depth = 1;
        $n = strlen($src);
        for ($j = $i; $j < $n; $j++) {
            if ($src[$j] === '{') {
                $depth++;
            } elseif ($src[$j] === '}' && --$depth === 0) {
                return substr($src, $i, $j - $i);
            }
        }

        return null;
    }
}
