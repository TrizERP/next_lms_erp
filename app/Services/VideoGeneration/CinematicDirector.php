<?php

namespace App\Services\VideoGeneration;

use App\Services\StudyDeck\Contracts\Completer;
use App\Services\StudyDeck\ExtractsJson;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Director stage of the experimental "Cinematic 3D" style. The scene compiler (video-engine, deterministic, no model) already turns every
 * approved plan scene into a 3D scene; it cannot judge which library prop pictures an idea best, so many units stay plain shapes. This asks
 * that ONE question for the whole chapter in ONE batched call, and only names from the engine's own lists can come back:
 *   1. cache       an unchanged plan and engine re-use the stored answer (no call)
 *   2. direct      one call: per scene an optional setting and a prop per content unit
 *   3. validate    every name is checked against the engine vocabulary (near misses snapped); a scene the compiler then rejects keeps no hints
 *   4. repair      at most one call, only for scenes whose answer had invalid names
 *   5. check       one batched call on the check models: is showing this unit as this prop faithful? Misleading pictures are dropped; if the
 *                  check cannot run, every hint is dropped (the compiler's own choice is always safe)
 * A failure anywhere returns no hints: the video still renders with the deterministic compile, and the report says why.
 */
class CinematicDirector
{
    use ExtractsJson;

    /** Raise when the prompt or the hint format changes: cached answers from older versions are then ignored. */
    private const VERSION = 2;

    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness())
    {
    }

    /**
     * @param list<array<string,mixed>> $scenes approved plan scenes
     * @param array<string,mixed> $brief ChapterBrief::build() (concepts) plus `standard`
     * @return array{hints:array<string,array<string,mixed>>,report:array<string,mixed>}
     */
    public function direct(array $scenes, array $brief, string $workAbs, Completer $completer): array
    {
        $t0 = microtime(true);
        $concepts = array_values((array) ($brief['concepts'] ?? []));
        $key = $this->cacheKey($scenes, $concepts);
        $cacheFile = rtrim($workAbs, '/\\') . '/cinematic3d.json';
        $cached = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && ($cached['key'] ?? null) === $key) {
            return ['hints' => (array) $cached['hints'], 'report' => ['cached' => true] + (array) $cached['report']];
        }

        $report = ['cached' => false, 'calls' => 0, 'repair_calls' => 0, 'check_calls' => 0, 'issues' => [], 'dropped' => []];
        $hints = [];
        try {
            $vocab = $this->engine(['--vocab']);
            $names = array_column((array) $vocab['props'], 'name');
            $base = $this->engine(['--in'], ['scenes' => $scenes, 'concepts' => $concepts]);
            $byId = [];
            foreach ($base['scenes'] as $s) {
                $byId[$s['id']] = $s;
            }

            // 2. one batched call
            $answer = $this->ask($completer, 'direct', $this->prompt($scenes, $byId, $vocab, $brief), $report);
            [$hints, $invalid] = $this->accept($answer, $byId, $names, array_keys((array) $vocab['envs']));

            // 4. at most one repair call, for the scenes whose answer named things that do not exist
            if ($invalid !== []) {
                $report['issues'] = array_merge($report['issues'], array_merge(...array_values($invalid)));
                $only = array_values(array_filter($scenes, fn ($s) => isset($invalid[(string) $s['id']])));
                $fix = $this->ask($completer, 'direct_repair', $this->prompt($only, $byId, $vocab, $brief, $invalid), $report, true);
                [$fixed, $still] = $this->accept($fix, $byId, $names, array_keys((array) $vocab['envs']));
                foreach ($fixed as $id => $h) {
                    $hints[$id] = $h;
                }
                foreach ($still as $id => $problems) {
                    $report['dropped'][] = ['scene' => $id, 'reason' => 'invalid names after repair: ' . implode('; ', array_slice($problems, 0, 3))];
                }
            }

            // 5. fidelity check of every chosen picture
            $hints = $this->check($completer, $hints, $scenes, $byId, $vocab, $report);

            // 3. the compiler has the last word: a scene it cannot build with the hints keeps its deterministic version
            $final = $this->engine(['--in'], ['scenes' => $scenes, 'concepts' => $concepts, 'hints' => (object) $hints]);
            foreach ($final['scenes'] as $s) {
                $before = $byId[$s['id']] ?? null;
                if (isset($hints[$s['id']]) && (!$s['ok'] || count($s['fallbacks']) > count($before['fallbacks'] ?? []))) {
                    unset($hints[$s['id']]);
                    $report['dropped'][] = ['scene' => $s['id'], 'reason' => 'the compiler could not build the scene with these choices'];
                }
            }
            $report['units'] = $this->unitStats($base['scenes'], $final['scenes'], $hints);
        } catch (Throwable $e) {
            Log::warning('Cinematic 3D director stage failed; the deterministic compile is used', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            $hints = [];
            $report['issues'][] = 'Director stage failed: ' . mb_substr($e->getMessage(), 0, 200);
        }

        $report['usage'] = method_exists($completer, 'usage') ? $completer->usage()?->summary() : null;
        $report['seconds'] = round(microtime(true) - $t0, 1);
        $report['version'] = self::VERSION;
        if ($hints !== [] || $report['issues'] === []) {
            // A failed run is not cached, so the next render tries again; a good (or empty but clean) answer is.
            @file_put_contents($cacheFile, json_encode(['key' => $key, 'hints' => $hints, 'report' => $report], JSON_UNESCAPED_UNICODE));
        }

        return ['hints' => $hints, 'report' => $report];
    }

    /** What the answer depends on: narration and visual content of every scene, the concepts, the engine's compiler and this prompt. */
    private function cacheKey(array $scenes, array $concepts): string
    {
        $dir = rtrim((string) config('video_generation.engine.dir'), '/\\') . '/src/cinematic3d';
        $engine = '';
        foreach (array_merge([$dir . '/types.ts'], glob($dir . '/compile/*.ts') ?: []) as $f) {
            if (!str_ends_with($f, '.test.ts')) {
                $engine .= md5_file($f);
            }
        }
        $plan = array_map(fn ($s) => [$s['id'] ?? '', $s['narration'] ?? '', $s['sentences'] ?? [], $s['visual']['template'] ?? '', $s['visual']['params'] ?? [], $s['concept_ids'] ?? []], $scenes);

        // This file's own hash: any change to the prompts above also invalidates answers cached under the old ones.
        return sha1(json_encode([self::VERSION, (string) @md5_file(__FILE__), $plan, array_column($concepts, 'name', 'id'), md5($engine)], JSON_UNESCAPED_UNICODE));
    }

    /** @param list<string> $args */
    private function engine(array $args, ?array $input = null): array
    {
        $tmp = null;
        if ($input !== null) {
            $tmp = tempnam(sys_get_temp_dir(), 'c3d-');
            file_put_contents($tmp, json_encode($input, JSON_UNESCAPED_UNICODE));
            $args[] = $tmp;
        }
        try {
            $p = new Process(array_merge([$this->readiness->node(), 'scripts/direct.mjs'], $args), (string) config('video_generation.engine.dir'), $this->readiness->env());
            $p->setTimeout(180);
            $p->run();
            $json = json_decode($p->getOutput(), true);
            if (!$p->isSuccessful() || !is_array($json)) {
                throw new RuntimeException('The 3D scene compiler did not answer: ' . mb_substr(trim($p->getErrorOutput()), -200));
            }

            return $json;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    private function prompt(array $scenes, array $byId, array $vocab, array $brief, array $errors = []): string
    {
        $table = [];
        foreach ($scenes as $s) {
            $c = $byId[(string) $s['id']] ?? ['units' => []];
            $words = preg_split('/\s+/', trim((string) ($s['narration'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $table[] = array_filter([
                'id' => (string) $s['id'], 'title' => (string) ($s['title'] ?? ''),
                'narration' => implode(' ', array_slice($words, 0, 70)) . (count($words) > 70 ? ' …' : ''),
                'units' => array_map(fn ($u, $i) => ['u' => $i + 1, 'text' => $u['text'], 'now' => $u['became']], $c['units'], array_keys($c['units'])),
                'setting_now' => $c['env'] ?? null,
                'fix_these_errors' => $errors[(string) $s['id']] ?? null,
            ], fn ($v) => $v !== null && $v !== []);
        }
        $props = implode("\n", array_map(fn ($p) => '- ' . $p['name'] . ': ' . $p['about'], (array) $vocab['props']));
        $envs = implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys((array) $vocab['envs']), (array) $vocab['envs']));
        $standard = trim((string) ($brief['standard'] ?? ''));

        return "An animated 3D lesson" . ($standard !== '' ? " for {$standard}" : '') . " shows each scene's content units as objects. Each unit is now either a library prop or a plain shape (\"now\").\n"
            . "Choose, per unit, the library prop that makes its meaning clearer to the student.\n"
            . "Rules:\n"
            . "- Use ONLY names from PROPS, exactly as written. Never invent a name.\n"
            . "- Choose a prop only if it IS the thing, or a standard, accurate classroom picture of it. A wrong or confusing picture is worse than a plain shape: then leave the unit out.\n"
            . "- Use \"none\" only to remove a current prop that could mislead.\n"
            . "- Do not give two different units of one scene the same prop unless they are the same thing.\n"
            . "- \"env\" is optional: one SETTING name, only when it clearly suits the scene better than \"setting_now\".\n"
            . "- \"why\": at most 12 words.\n\n"
            . "PROPS:\n{$props}\n\nSETTINGS:\n{$envs}\n\n"
            . 'SCENES: ' . json_encode($table, JSON_UNESCAPED_UNICODE) . "\n\n"
            . 'Reply with JSON only: {"scenes":[{"id":"s1","env":"daylight","props":[{"u":1,"prop":"tree"}],"why":"..."}]} with every scene id; "props" may be empty.';
    }

    private function ask(Completer $completer, string $stage, string $prompt, array &$report, bool $repair = false): array
    {
        if (method_exists($completer, 'stage')) {
            $completer->stage($stage);
        }
        $report[$repair ? 'repair_calls' : 'calls']++;
        $system = 'You are the art director of animated school lessons. You pick objects from a fixed library so pictures teach correctly. Reply with one valid JSON object only, no markdown.';

        return $this->extractJsonSalvaging($completer->complete($system, $prompt, 8000));
    }

    /**
     * @param list<string> $names
     * @param list<string> $envs
     * @return array{0:array<string,array<string,mixed>>,1:array<string,list<string>>} accepted hints by scene, problems by scene
     */
    private function accept(array $answer, array $byId, array $names, array $envs): array
    {
        $rows = array_is_list($answer) ? $answer : (array) ($answer['scenes'] ?? []);
        $hints = [];
        $invalid = [];
        foreach ($rows as $r) {
            $id = is_array($r) ? (string) ($r['id'] ?? '') : '';
            if (!isset($byId[$id])) {
                continue;
            }
            $units = $byId[$id]['units'];
            $h = [];
            $env = trim((string) ($r['env'] ?? ''));
            if ($env !== '' && $env !== ($byId[$id]['env'] ?? '')) {
                if (in_array($env, $envs, true)) {
                    $h['env'] = $env;
                } else {
                    $invalid[$id][] = "unknown setting \"{$env}\"";
                }
            }
            foreach ((array) ($r['props'] ?? []) as $p) {
                $u = (int) ($p['u'] ?? 0);
                $name = $this->snap((string) ($p['prop'] ?? ''), $names);
                if ($u < 1 || $u > count($units)) {
                    $invalid[$id][] = "unit {$u} does not exist";
                } elseif ($name === null) {
                    $invalid[$id][] = 'unknown prop "' . mb_substr((string) ($p['prop'] ?? ''), 0, 40) . '"';
                } elseif ($name !== $units[$u - 1]['became']) {
                    $h['props'][$units[$u - 1]['key']] = $name;
                }
            }
            if ($h !== []) {
                $h['why'] = mb_substr((string) ($r['why'] ?? ''), 0, 120);
                $hints[$id] = $h;
            }
        }

        return [$hints, $invalid];
    }

    /** Exact name, the default variant of a bare prop name, or a near miss (typo, spacing); anything else is not a prop. */
    private function snap(string $name, array $names): ?string
    {
        $n = strtolower(trim(str_replace([' ', '-'], '_', $name)));
        if ($n === 'none' || in_array($n, $names, true)) {
            return $n;
        }
        foreach ($names as $v) {
            if (str_starts_with($v, $n . ':')) {
                return $v;
            }
        }
        foreach ($names as $v) {
            if (levenshtein($n, $v) <= 2) {
                return $v;
            }
        }

        return null;
    }

    /** One batched fidelity check (check models). Only "faithful" and "analogy" survive; nothing survives an unanswered check. */
    private function check(Completer $completer, array $hints, array $scenes, array $byId, array $vocab, array &$report): array
    {
        $about = array_column((array) $vocab['props'], 'about', 'name');
        $narr = array_column($scenes, 'narration', 'id');
        $items = [];
        foreach ($hints as $id => $h) {
            foreach ((array) ($h['props'] ?? []) as $unitKey => $prop) {
                if ($prop === 'none') {
                    continue;
                }
                $unit = current(array_filter($byId[$id]['units'], fn ($u) => $u['key'] === $unitKey));
                $words = preg_split('/\s+/', (string) ($narr[$id] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $items[] = ['k' => count($items) + 1, 'scene' => $id, 'unit_key' => $unitKey, 'narration' => implode(' ', array_slice($words, 0, 60)), 'unit' => $unit['text'] ?? '', 'shown_as' => $about[$prop] ?? $prop];
            }
        }
        if ($items === []) {
            return $hints;
        }
        if (method_exists($completer, 'stage')) {
            $completer->stage('fact_check');
        }
        $report['check_calls']++;
        $ask = array_map(fn ($i) => ['k' => $i['k'], 'narration' => $i['narration'], 'unit' => $i['unit'], 'shown_as' => $i['shown_as']], $items);
        $prompt = "An animated lesson shows each idea (\"unit\") as an object (\"shown_as\"). For each item judge the picture against the narration only:\n"
            . "\"faithful\" (the object is that thing), \"analogy\" (a fair, common classroom comparison that teaches nothing false), \"misleading\" (it could teach something false or confuse a student; say why in \"note\").\n"
            . 'Items: ' . json_encode($ask, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Reply with JSON only: {"items":[{"k":1,"verdict":"faithful|analogy|misleading","note":""}]}';
        try {
            $reply = $this->extractJsonSalvaging($completer->complete('You are a careful science teacher reviewing lesson pictures. Reply with one valid JSON object only.', $prompt, 6000));
        } catch (Throwable $e) {
            $report['dropped'][] = ['scene' => '*', 'reason' => 'the picture check could not run, so no director choice is used: ' . mb_substr($e->getMessage(), 0, 120)];

            return [];
        }
        $verdict = [];
        foreach ((array) ($reply['items'] ?? $reply) as $r) {
            if (is_array($r) && isset($r['k'])) {
                $verdict[(int) $r['k']] = ['v' => (string) ($r['verdict'] ?? ''), 'note' => mb_substr((string) ($r['note'] ?? ''), 0, 160)];
            }
        }
        $counts = ['faithful' => 0, 'analogy' => 0, 'misleading' => 0, 'unchecked' => 0];
        foreach ($items as $i) {
            $v = $verdict[$i['k']]['v'] ?? 'unchecked';
            $v = isset($counts[$v]) ? $v : 'unchecked';
            $counts[$v]++;
            if ($v === 'misleading' || $v === 'unchecked') {
                unset($hints[$i['scene']]['props'][$i['unit_key']]);
                $report['dropped'][] = ['scene' => $i['scene'], 'reason' => "\"{$i['unit']}\" as {$i['shown_as']}: {$v}" . (($verdict[$i['k']]['note'] ?? '') !== '' ? ' (' . $verdict[$i['k']]['note'] . ')' : '')];
            }
        }
        $report['picture_check'] = $counts;
        foreach ($hints as $id => $h) {
            if (empty($h['props']) && empty($h['env'])) {
                unset($hints[$id]);
            }
        }

        return $hints;
    }

    private function unitStats(array $before, array $after, array $hints): array
    {
        $count = fn (array $scenes) => array_sum(array_map(fn ($s) => count(array_filter($s['units'], fn ($u) => str_starts_with($u['became'], 'shape:'))), $scenes));
        // What the director changed, unit by unit: a shape that became a prop, a prop swapped for a better one, a misleading prop removed.
        $was = [];
        foreach ($before as $s) {
            foreach ($s['units'] as $u) {
                $was[$s['id'] . '|' . $u['key']] = $u['became'];
            }
        }
        $change = ['shape_to_prop' => 0, 'prop_swapped' => 0, 'misleading_prop_removed' => 0];
        foreach ($after as $s) {
            foreach ($s['units'] as $u) {
                $old = $was[$s['id'] . '|' . $u['key']] ?? null;
                if ($old === null || $old === $u['became']) {
                    continue;
                }
                $oldShape = str_starts_with($old, 'shape:');
                $newShape = str_starts_with($u['became'], 'shape:');
                $k = $oldShape && !$newShape ? 'shape_to_prop' : (!$oldShape && $newShape ? 'misleading_prop_removed' : (!$oldShape ? 'prop_swapped' : null));
                if ($k !== null) {
                    $change[$k]++;
                }
            }
        }

        return $change + [
            'total' => array_sum(array_map(fn ($s) => count($s['units']), $before)),
            'plain_shapes_before' => $count($before), 'plain_shapes_after' => $count($after),
            'props_before' => array_sum(array_column($before, 'props')), 'props_after' => array_sum(array_column($after, 'props')),
            'scenes_with_hints' => count($hints), 'settings_changed' => count(array_filter($hints, fn ($h) => isset($h['env']))),
        ];
    }
}
