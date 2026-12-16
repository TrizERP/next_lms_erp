<?php

namespace App\Domain\AI\DevPilot\Work;

use App\Domain\AI\DevPilot\DevPilotPolicy;
use App\Domain\AI\ModuleAutomation\ModuleAnalyzer;
use Closure;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Builds the seed folder a development sandbox starts from, out of a module's REAL files, so nobody has to assemble one by
 * hand. For each module it reads the registered routes (the same way ModuleAnalyzer does), then copies the controllers behind
 * them, the models they import, the module's views, and the route file that registers them, keeping each file at its path
 * relative to the application root. That is what lets an approved sandbox change be written back to the same place.
 *
 * It also writes SCHEMA.md (the live column names and types of the tables the module uses, never rows) so the agents plan
 * against the real database, and tests/run.php (a PHP syntax check of every .php file), the seed's test command.
 * Credential files are never copied. Read-only with respect to the application.
 */
final class ModuleSeedBuilder
{
    private const MAX_FILES = 250;

    private const MAX_FRONTEND_FILES = 60;

    /**
     * @param Closure|null $root fn(): string  the application root (the live folder), overridable for tests
     * @param Closure|null $frontendRoot fn(): string  the Next.js folder ('' when absent), overridable for tests
     */
    public function __construct(
        private readonly DevPilotPolicy $policy,
        private readonly ?Closure $root = null,
        private readonly ?ModuleAnalyzer $analyzer = null,
        private readonly ?Closure $frontendRoot = null,
    ) {
    }

    /**
     * @param  array<int, array{module: string, label?: string, href?: string}>  $modules  target first, then an optional source
     * @return array{path: string, files: int, frontend_files: int, per_module: array<string, int>, tables: array<int, string>}
     */
    public function build(int $instituteId, array $modules): array
    {
        $base = $this->appRoot();
        $files = [];
        $tables = [];
        $per = [];
        $front = [];
        $frontBase = $this->frontBase();

        foreach ($modules as $m) {
            $variants = $this->variants($m['module'], $m['label'] ?? '');
            $found = [];
            $analysis = null;
            foreach ($variants as $v) {
                $a = ($this->analyzer ?? new ModuleAnalyzer())->analyze($v);
                if ($a['routes_found'] > 0) {
                    $analysis = $a;
                    break;
                }
            }
            if ($analysis !== null) {
                foreach ($analysis['controllers'] as $class) {
                    $file = $this->classFile($class, $base);
                    if ($file) {
                        $found[$file] = true;
                        foreach ($this->importedModels((string) file_get_contents($base . '/' . $file), $base) as $mf) {
                            $found[$mf] = true;
                        }
                        foreach ($this->viewsIn((string) file_get_contents($base . '/' . $file), $base) as $vf) {
                            $found[$vf] = true;
                        }
                    }
                }
                foreach ($analysis['tables'] as $t) {
                    $tables[$t['name']] = true;
                }
            }
            foreach ($variants as $v) {
                foreach ($this->dirFiles($base, 'resources/views/' . $v) as $vf) {
                    $found[$vf] = true;
                }
                foreach ($this->routeFilesFor($base, $v) as $rf) {
                    $found[$rf] = true;
                }
            }
            if ($frontBase !== null) {
                foreach ($this->frontendFiles($frontBase, (string) ($m['href'] ?? ''), $variants) as $ff) {
                    $front[$ff] = true;
                }
            }
            $per[$m['module']] = count($found) + count($front);
            $files += $found;
        }

        $rel = array_values(array_filter(array_keys($files), fn (string $f) => $this->copyable($base, $f)));
        $frontRel = array_keys($front);
        if ($rel === [] && $frontRel === []) {
            throw WorkException::invalid('No code was found for the chosen module(s), so there is nothing for the agents to work on.');
        }

        // Keep total files (backend + frontend + tests/run.php + SCHEMA.md) within the sandbox cap, keeping target module files first.
        $budget = max(0, $this->policy->maxFiles() - 2);
        $rel = array_slice($rel, 0, self::MAX_FILES);
        $frontRel = array_slice($frontRel, 0, self::MAX_FRONTEND_FILES);
        if ($budget > 0 && count($rel) + count($frontRel) > $budget) {
            $frontCap = $rel === [] ? $budget : min(count($frontRel), max(1, min(self::MAX_FRONTEND_FILES, intdiv($budget, 3))));
            $frontRel = array_slice($frontRel, 0, $frontCap);
            $rel = array_slice($rel, 0, max(0, $budget - count($frontRel)));
        }
        sort($rel);
        sort($frontRel);

        $target = rtrim($this->policy->seedBuildRoot(), '/\\') . '/' . $instituteId . '/' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        // A big source module (Fees has hundreds of routes) can take longer than the web request's 60 s: lift the limit
        // for this build, and write the test runner FIRST so a seed is never left without it.
        @set_time_limit(300);
        $this->put($target . '/tests/run.php', self::RUNNER);
        foreach ($rel as $f) {
            $dest = $target . '/' . $f;
            if (! is_dir(dirname($dest)) && ! @mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) {
                throw new \RuntimeException('Could not create the seed folder.');
            }
            copy($base . '/' . $f, $dest);
        }
        foreach ($frontRel as $f) {
            $dest = $target . '/frontend/' . $f;
            if (! is_dir(dirname($dest)) && ! @mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) {
                throw new \RuntimeException('Could not create the seed folder.');
            }
            copy($frontBase . '/' . $f, $dest);
        }
        $this->put($target . '/SCHEMA.md', $this->schemaDoc(array_keys($tables)));

        return ['path' => (string) realpath($target), 'files' => count($rel) + count($frontRel) + 2, 'frontend_files' => count($frontRel), 'per_module' => $per, 'tables' => array_keys($tables)];
    }

    /** The runner the sandbox's tests execute: a PHP syntax check of every .php file in the seed. Needs no database. (The frontend TypeScript check runs outside the sandbox: see FrontendTypeCheck.) */
    private const RUNNER = <<<'PHP'
<?php
// Syntax check of every PHP file in this workspace. Exit code 1 when any file does not parse.
$root = dirname(__DIR__);
$bad = 0;
$count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!$f->isFile() || substr($p, -4) !== '.php' || strpos($p, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR) !== false || substr($p, -10) === '.blade.php') {
        continue;
    }
    $count++;
    try {
        token_get_all((string) file_get_contents($p), TOKEN_PARSE);
    } catch (ParseError $e) {
        $bad++;
        echo 'FAIL ' . substr($p, strlen($root) + 1) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ")\n";
    }
}

echo ($bad === 0 ? 'OK ' : 'FAILED ') . $count . " php file(s) checked\n";
exit($bad === 0 ? 0 : 1);
PHP;

    /** The frontend folder, or null when it is not on this machine. */
    private function frontBase(): ?string
    {
        $r = $this->frontendRoot ? ($this->frontendRoot)() : $this->policy->frontendRoot();
        $real = $r !== '' ? realpath($r) : false;

        return $real !== false && is_dir($real) ? rtrim(str_replace('\\', '/', $real), '/') : null;
    }

    /**
     * The frontend (Next.js) source of the page a sidebar link points at: the folder app/<link path>, nearest existing parent
     * first but never a folder that is not specific to the module. Source files only, capped, pages first.
     *
     * @return array<int, string> paths relative to the frontend folder
     */
    private function frontendFiles(string $base, string $href, array $variants = []): array
    {
        $byRoute = $this->frontendFilesByRoute($base, $href);

        return $byRoute !== [] ? $byRoute : $this->frontendFilesByName($base, $variants);
    }

    /**
     * Most modules open at a generic route (/modules/transport/operations) that mounts screens kept in their own folder
     * (app/Transportation/...). When the route has no folder of its own, find that screens folder by the module's name.
     *
     * @param  array<int, string>  $variants  the module's key and label in snake_case and kebab-case
     * @return array<int, string> paths relative to the frontend folder
     */
    private function frontendFilesByName(string $base, array $variants): array
    {
        $key = static fn (string $v): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower($v));
        $wanted = array_values(array_filter(array_unique(array_map($key, $variants)), static fn (string $v) => strlen($v) >= 5));
        if ($wanted === [] || ! is_dir($base . '/app')) {
            return [];
        }
        $dirs = [];
        foreach (scandir($base . '/app') ?: [] as $d) {
            if ($d === '.' || $d === '..' || $d[0] === '_' || $d[0] === '[' || ! is_dir($base . '/app/' . $d)) {
                continue;
            }
            $name = $key($d);
            foreach ($wanted as $w) {
                if ($name === $w || str_starts_with($name, $w)) {
                    $dirs[] = 'app/' . $d;
                    break;
                }
            }
        }
        // Screens are also listed by route in the generated screen map; a route whose folder names carry the module's first word
        // (visitor -> admin-services/add-visitor) belongs to the module even when it sits in a folder shared with others.
        $map = $base . '/app/_lib/module-screens.generated.ts';
        $tokens = array_values(array_unique(array_filter(array_map(static fn (string $v) => (string) preg_replace('/[^a-z0-9]+/', '', strtolower(explode('_', str_replace('-', '_', $v))[0])), $variants), static fn (string $t) => strlen($t) >= 5)));
        if ($dirs === [] && $tokens !== [] && is_file($map)) {
            preg_match_all("#'/([A-Za-z0-9_\\-/]+)': screen\\(\\(\\) => import\\('@/(app/[^']+)/page'\\)\\)#", (string) file_get_contents($map), $mm, PREG_SET_ORDER);
            foreach ($mm as $hit) {
                $last = strtolower(implode('/', array_slice(explode('/', $hit[1]), -2)));
                foreach ($tokens as $t) {
                    if (str_contains($last, $t)) {
                        $dirs[] = $hit[2];
                        break;
                    }
                }
            }
            $dirs = array_slice(array_values(array_unique($dirs)), 0, 12);
        }
        $all = [];
        foreach ($dirs as $dir) {
            foreach ($this->dirFiles($base, $dir) as $f) {
                if (preg_match('/\.(tsx?|jsx?|css)$/i', $f) === 1 && $this->copyable($base, $f)) {
                    $all[] = $f;
                }
            }
        }
        usort($all, static function (string $a, string $b): int {
            $pa = preg_match('#/(page|layout)\.[tj]sx?$#', $a) === 1 ? 0 : 1;
            $pb = preg_match('#/(page|layout)\.[tj]sx?$#', $b) === 1 ? 0 : 1;

            return [$pa, $a] <=> [$pb, $b];
        });

        return array_slice($this->withImports($base, $all), 0, self::MAX_FRONTEND_FILES);
    }

    /** @return array<int, string> */
    private function frontendFilesByRoute(string $base, string $href): array
    {
        $path = trim((string) parse_url($href, PHP_URL_PATH), '/');
        if ($path === '' || preg_match('#[^A-Za-z0-9_\-/\[\]]#', $path) === 1) {
            return [];
        }
        $segments = explode('/', $path);
        if ($segments[0] === 'modules') {
            return []; // /modules/<key>/<tab> is the shared shell for every module, not this module's own screens
        }
        for ($i = count($segments); $i >= 1; $i--) {
            $dir = 'app/' . implode('/', array_slice($segments, 0, $i));
            if (! is_dir($base . '/' . $dir)) {
                continue;
            }
            $all = array_values(array_filter(
                $this->dirFiles($base, $dir),
                fn (string $f) => preg_match('/\.(tsx?|jsx?|css)$/i', $f) === 1 && $this->copyable($base, $f)
            ));
            // A parent folder shared by many modules (app/ai, app/fees ...) is not "the module": only the exact route is.
            if ($i < count($segments) && count($all) > self::MAX_FRONTEND_FILES) {
                continue;
            }
            usort($all, static function (string $a, string $b): int {
                $pa = preg_match('#/(page|layout)\.[tj]sx?$#', $a) === 1 ? 0 : 1;
                $pb = preg_match('#/(page|layout)\.[tj]sx?$#', $b) === 1 ? 0 : 1;

                return [$pa, $a] <=> [$pb, $b];
            });

            return array_slice($this->withImports($base, $all), 0, self::MAX_FRONTEND_FILES);
        }

        return [];
    }

    /**
     * A page file is often a two-line wrapper around a component that lives elsewhere under app/ (page.tsx renders
     * ../_components/RegisterPage). Follow the local imports (relative, or "@/app/...") two levels deep so the agents see the
     * real screen code. Shared UI under @/components is not followed.
     *
     * @param  array<int, string>  $files
     * @return array<int, string>
     */
    private function withImports(string $base, array $files): array
    {
        $seen = array_flip($files);
        $queue = $files;
        for ($depth = 0; $depth < 2 && $queue !== [] && count($seen) < self::MAX_FRONTEND_FILES; $depth++) {
            $next = [];
            foreach ($queue as $f) {
                if (preg_match('/\.[tj]sx?$/i', $f) !== 1) {
                    continue;
                }
                $src = (string) @file_get_contents($base . '/' . $f);
                if (preg_match_all('/(?:from|import)\s*[\'"](\.{1,2}\/[^\'"]+|@\/app\/[^\'"]+)[\'"]/', $src, $m) < 1) {
                    continue;
                }
                foreach ($m[1] as $spec) {
                    $hit = $this->resolveImport($base, $f, $spec);
                    if ($hit !== null && ! isset($seen[$hit]) && count($seen) < self::MAX_FRONTEND_FILES) {
                        $seen[$hit] = true;
                        $next[] = $hit;
                    }
                }
            }
            $queue = $next;
        }

        return array_keys($seen);
    }

    private function resolveImport(string $base, string $from, string $spec): ?string
    {
        $path = str_starts_with($spec, '@/') ? substr($spec, 2) : dirname($from) . '/' . $spec;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            $seg === '..' ? array_pop($parts) : $parts[] = $seg;
        }
        $rel = implode('/', $parts);
        if (! str_starts_with($rel, 'app/')) {
            return null;
        }
        foreach (['', '.tsx', '.ts', '.jsx', '.js', '/index.tsx', '/index.ts'] as $ext) {
            $cand = $rel . $ext;
            if (preg_match('/\.(tsx?|jsx?|css)$/i', $cand) === 1 && is_file($base . '/' . $cand) && $this->copyable($base, $cand)) {
                return $cand;
            }
        }

        return null;
    }

    private function appRoot(): string
    {
        $r = $this->root ? ($this->root)() : base_path();

        return rtrim(str_replace('\\', '/', (string) realpath($r)), '/');
    }

    /** @return array<int, string> */
    private function variants(string $module, string $label): array
    {
        $norm = static fn (string $v): string => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($v)), '_');
        $out = [];
        foreach ([$module, $label] as $raw) {
            $n = $norm($raw);
            if ($n !== '') {
                $out[] = $n;
                $out[] = str_replace('_', '-', $n);
            }
        }

        return array_values(array_unique($out));
    }

    private function classFile(string $class, string $base): ?string
    {
        try {
            // Locate the file WITHOUT loading the class: some controllers run top-level
            // require() calls (e.g. Fees NACH loads PHPExcel) and a second load is a fatal error.
            $file = '';
            foreach (spl_autoload_functions() ?: [] as $loader) {
                if (is_array($loader) && $loader[0] instanceof \Composer\Autoload\ClassLoader) {
                    $file = str_replace('\\', '/', (string) $loader[0]->findFile(ltrim($class, '\\')));
                    if ($file !== '') {
                        $file = str_replace('\\', '/', (string) (realpath($file) ?: $file));
                        break;
                    }
                }
            }
            if ($file === '') {
                return null;
            }

            return str_starts_with($file, $base . '/') && ! str_contains($file, '/vendor/') ? substr($file, strlen($base) + 1) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<int, string> app/Models files the controller imports */
    private function importedModels(string $src, string $base): array
    {
        $out = [];
        if (preg_match_all('/^use\s+(App\\\\Models\\\\[A-Za-z0-9_\\\\]+)(?:\s+as\s+\w+)?;/m', $src, $m)) {
            foreach ($m[1] as $class) {
                $f = $this->classFile($class, $base);
                if ($f) {
                    $out[] = $f;
                }
            }
        }

        return $out;
    }

    /** @return array<int, string> blade files named in view('a.b') calls */
    private function viewsIn(string $src, string $base): array
    {
        $out = [];
        if (preg_match_all('/view\(\s*[\'"]([A-Za-z0-9_.\-\/]+)[\'"]/', $src, $m)) {
            foreach ($m[1] as $v) {
                $f = 'resources/views/' . str_replace('.', '/', $v) . '.blade.php';
                if (is_file($base . '/' . $f)) {
                    $out[] = $f;
                }
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function dirFiles(string $base, string $dir): array
    {
        $abs = $base . '/' . $dir;
        if (! is_dir($abs)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && ! $f->isLink()) {
                $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
            }
        }

        return $out;
    }

    /** @return array<int, string> route files that register this module's prefix */
    private function routeFilesFor(string $base, string $variant): array
    {
        $out = [];
        foreach (glob($base . '/routes/*.php') ?: [] as $f) {
            $src = (string) @file_get_contents($f);
            if (preg_match('/[\'"]prefix[\'"]\s*=>\s*[\'"]' . preg_quote($variant, '/') . '[\'"]|->prefix\(\s*[\'"]' . preg_quote($variant, '/') . '[\'"]/i', $src)) {
                $out[] = 'routes/' . basename($f);
            }
        }

        return $out;
    }

    private function copyable(string $base, string $rel): bool
    {
        $abs = $base . '/' . $rel;
        $name = strtolower(basename($rel));
        if (! is_file($abs) || is_link($abs) || str_contains($rel, '..')) {
            return false;
        }
        foreach (['.env*', '*.key', '*.pem', '*.p12', 'id_rsa*', '*secret*', '*credential*'] as $p) {
            if (fnmatch($p, $name)) {
                return false;
            }
        }

        return filesize($abs) <= $this->policy->maxFileBytes();
    }

    /** @param array<int, string> $tables */
    private function schemaDoc(array $tables): string
    {
        $out = "# Live database structure of the tables this module uses\n\nColumn names and types only. No rows. Follow these names and the existing sub_institute_id tenant column.\n";
        foreach ($tables as $t) {
            $out .= "\n## {$t}\n";
            try {
                $cols = method_exists(Schema::class, 'getColumns') ? Schema::getColumns($t) : [];
                if ($cols !== []) {
                    foreach ($cols as $c) {
                        $out .= '- ' . $c['name'] . ' (' . ($c['type'] ?? '?') . (($c['nullable'] ?? false) ? ', nullable' : '') . ")\n";
                    }
                    continue;
                }
                foreach (Schema::getColumnListing($t) as $c) {
                    $out .= "- {$c}\n";
                }
            } catch (Throwable) {
                $out .= "- (structure could not be read)\n";
            }
        }

        return $out;
    }

    private function put(string $path, string $content): void
    {
        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $content);
    }
}
