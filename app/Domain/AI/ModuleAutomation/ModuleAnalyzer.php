<?php

namespace App\Domain\AI\ModuleAutomation;

use Closure;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Throwable;

/**
 * Reads how a module REALLY works before anything is generated for it. Strictly read-only: it looks at the registered
 * routes, the source of the controllers behind them, the models they use, and the live table structure (names and
 * columns only, never rows). Nothing is assumed: a table that the code mentions but that does not exist is reported as
 * unresolved and is never used by a generated agent.
 *
 * The three inputs are closures so the analysis can be exercised against a fixture without the shared database:
 *   $routes(module)   => list<['method','uri','action']>
 *   $sources(classes) => ['Class' => ['file' => path, 'source' => php text]]
 *   $schema(table)    => ['columns' => list<string>]|null   (null = the table does not exist)
 */
final class ModuleAnalyzer
{
    /** Framework / platform tables that are never a module's business data. */
    private const SYSTEM_TABLES = ['migrations', 'sessions', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'password_resets', 'personal_access_tokens', 'users_tokens'];
    public const TENANT_COLUMN = 'sub_institute_id';

    /** @param Closure|null $routes @param Closure|null $sources @param Closure|null $schema @param Closure|null $existingAgents fn(module): list<array> */
    public function __construct(
        private readonly ?Closure $routes = null,
        private readonly ?Closure $sources = null,
        private readonly ?Closure $schema = null,
        private readonly ?Closure $existingAgents = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function analyze(string $module): array
    {
        $module = strtolower(trim($module));
        $routes = $this->routesFor($module);
        $classes = [];
        foreach ($routes as $r) {
            $class = strstr((string) $r['action'], '@', true) ?: '';
            if ($class !== '' && str_contains($class, '\\')) {
                $classes[$class] = true;
            }
        }
        $sources = ($this->sources ?? static fn (array $c): array => self::sourcesFor($c))(array_keys($classes));

        /** @var array<string, array{read: bool, write: bool, via: array<int, string>}> $found */
        $found = [];
        $models = [];
        foreach ($sources as $class => $info) {
            $src = (string) ($info['source'] ?? '');
            foreach (self::tablesIn($src) as $t => $mode) {
                $found[$t] ??= ['read' => false, 'write' => false, 'via' => []];
                $found[$t][$mode] = true;
                $found[$t]['via'][$class] = true;
            }
            foreach (self::modelTablesIn($src) as $t => $mode) {
                $found[$t] ??= ['read' => false, 'write' => false, 'via' => []];
                $found[$t][$mode] = true;
                $found[$t]['via'][$class] = true;
                $models[$t] = true;
            }
        }

        $tables = [];
        $unresolved = [];
        foreach ($found as $name => $f) {
            if (in_array($name, self::SYSTEM_TABLES, true) || str_starts_with($name, 'ai_')) {
                continue;
            }
            $def = ($this->schema ?? static fn (string $t): ?array => self::liveSchema($t))($name);
            if ($def === null) {
                $unresolved[] = $name;
                continue;
            }
            $cols = array_values(array_map('strval', $def['columns']));
            $tables[] = [
                'name' => $name,
                'columns' => $cols,
                'tenant_column' => in_array(self::TENANT_COLUMN, $cols, true) ? self::TENANT_COLUMN : null,
                'access' => $f['read'] && $f['write'] ? 'read_write' : ($f['write'] ? 'write' : 'read'),
                'used_by' => array_keys($f['via']),
                'source' => isset($models[$name]) ? 'model' : 'query',
            ];
        }
        usort($tables, static fn ($a, $b) => strcmp($a['name'], $b['name']));

        $manual = ['views' => 0, 'mutations' => 0, 'endpoints' => []];
        foreach ($routes as $r) {
            $isRead = in_array(strtoupper((string) $r['method']), ['GET', 'HEAD'], true);
            $manual[$isRead ? 'views' : 'mutations']++;
            if (count($manual['endpoints']) < 40) {
                $manual['endpoints'][] = ['method' => $r['method'], 'uri' => $r['uri'], 'action' => $r['action']];
            }
        }

        $existing = ($this->existingAgents ?? static fn (string $m): array => [])($module);

        return [
            'module' => $module,
            'routes_found' => count($routes),
            'controllers' => array_keys($classes),
            'manual_workflow' => $manual,
            'tables' => $tables,
            'unresolved_tables' => $unresolved,
            'tenant_isolated' => $tables !== [] && count(array_filter($tables, static fn ($t) => $t['tenant_column'] === null)) === 0,
            'tables_without_tenant_column' => array_values(array_map(static fn ($t) => $t['name'], array_filter($tables, static fn ($t) => $t['tenant_column'] === null))),
            'existing_agents' => $existing,
            'analyzed_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<int, array{method: string, uri: string, action: string}> */
    private function routesFor(string $module): array
    {
        if ($this->routes !== null) {
            return array_values(($this->routes)($module));
        }
        $variants = array_unique([$module, str_replace('_', '-', $module), str_replace('-', '_', $module)]);
        $out = [];
        try {
            foreach (app('router')->getRoutes() as $route) {
                $uri = $route->uri();
                if (str_starts_with($uri, 'api/ai/') || str_starts_with($uri, 'ai/')) {
                    continue;   // the AI platform's own endpoints are not the module's manual workflow
                }
                $hit = false;
                foreach ($variants as $v) {
                    if (preg_match('#(^|/)' . preg_quote($v, '#') . '(/|$|-|_)#i', $uri)) {
                        $hit = true;
                        break;
                    }
                }
                $action = $route->getActionName();
                if ($hit && $action !== 'Closure') {
                    $out[] = ['method' => (string) ($route->methods()[0] ?? 'GET'), 'uri' => $uri, 'action' => $action];
                }
            }
        } catch (Throwable) {
        }

        return $out;
    }

    /** @param array<int, string> $classes @return array<string, array{file: string, source: string}> */
    private static function sourcesFor(array $classes): array
    {
        $out = [];
        foreach ($classes as $c) {
            try {
                // Find the file without loading the class: some controllers run top-level require() calls
                // (Fees NACH loads PHPExcel) and loading a second one is a fatal error.
                $file = null;
                foreach (spl_autoload_functions() ?: [] as $loader) {
                    if (is_array($loader) && $loader[0] instanceof \Composer\Autoload\ClassLoader) {
                        $found = $loader[0]->findFile(ltrim($c, '\\'));
                        if ($found) {
                            $file = $found;
                            break;
                        }
                    }
                }
                if ($file && is_file($file)) {
                    $out[$c] = ['file' => $file, 'source' => (string) file_get_contents($file)];
                }
            } catch (Throwable) {
            }
        }

        return $out;
    }

    /** @return array{columns: array<int, string>}|null column NAMES only, from the live schema */
    private static function liveSchema(string $table): ?array
    {
        try {
            if (! Schema::hasTable($table)) {
                return null;
            }

            return ['columns' => Schema::getColumnListing($table)];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Tables a source file reads or writes, classified by the verb that follows the table reference.
     *
     * @return array<string, 'read'|'write'>
     */
    public static function tablesIn(string $src): array
    {
        $out = [];
        $mark = static function (string $t, string $mode) use (&$out): void {
            $t = strtolower(trim($t, '`"\' '));
            if (preg_match('/^[a-z_][a-z0-9_]*$/', $t) !== 1) {
                return;
            }
            if (($out[$t] ?? null) !== 'write') {
                $out[$t] = $mode;
            }
            if ($mode === 'write') {
                $out[$t] = 'write';
            }
        };
        // Builder: DB::table('x') ... the statement up to the next semicolon decides read or write.
        if (preg_match_all("/DB::(?:connection\([^)]*\)->)?table\(\s*['\"]([A-Za-z0-9_]+)['\"]\s*\)(.*?);/s", $src, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $mark($x[1], preg_match('/->\s*(insert|insertGetId|insertOrIgnore|update|updateOrInsert|upsert|delete|truncate|increment|decrement)\s*\(/', $x[2]) ? 'write' : 'read');
            }
        }
        // Raw SQL strings.
        foreach (['/\bINSERT\s+(?:IGNORE\s+)?INTO\s+`?([A-Za-z0-9_]+)`?/i', '/\bUPDATE\s+`?([A-Za-z0-9_]+)`?\s+SET\b/i', '/\bDELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?/i'] as $re) {
            if (preg_match_all($re, $src, $m)) {
                foreach ($m[1] as $t) {
                    $mark($t, 'write');
                }
            }
        }
        if (preg_match_all('/\b(?:FROM|JOIN)\s+`?([A-Za-z0-9_]+)`?/i', $src, $m)) {
            foreach ($m[1] as $t) {
                $mark($t, 'read');
            }
        }

        return $out;
    }

    /** @return array<string, 'read'|'write'> tables of the Eloquent models a controller imports, from their own $table property */
    public static function modelTablesIn(string $src): array
    {
        $out = [];
        if (! preg_match_all('/^use\s+(App\\\\Models\\\\[A-Za-z0-9_\\\\]+);/m', $src, $m)) {
            return $out;
        }
        foreach ($m[1] as $fqcn) {
            try {
                if (! class_exists($fqcn)) {
                    continue;
                }
                $short = substr(strrchr($fqcn, '\\'), 1);
                $table = (new $fqcn())->getTable();
                $writes = preg_match('/\b' . preg_quote($short, '/') . '::(create|insert|updateOrCreate|firstOrCreate|destroy|truncate)\b|new\s+' . preg_quote($short, '/') . '\b/', $src) === 1;
                $out[$table] = $writes ? 'write' : 'read';
            } catch (Throwable) {
            }
        }

        return $out;
    }
}
