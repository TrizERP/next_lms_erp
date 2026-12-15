<?php

namespace App\Services\VideoGeneration;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The planner's door to the universal visual engine (lms_k12/video-engine, src/v2). Nothing here names a subject, chapter or standard.
 *
 * The engine owns what can be drawn: a catalogue of components (whiteboard writing, number lines, fraction models, graphs, 3D solids ...), each with a
 * parameter schema and exact-maths checks. This class asks the engine (one Node process per call, `scripts/v2-plan.mjs`) for three things:
 *   digest  the catalogue as text for the planner, limited to the components the chosen visual style may use
 *   check   a deterministic verdict on planned scenes: known components, valid parameters, true maths, time references that exist
 *   bind    `{sentence, say}` time references resolved to the display token the voice actually spoke, so a panel appears on its word
 *
 * It is active only while features.visual_engine_v2 is on AND the project's visual style is one of video_generation.visual_engine_v2.styles; every other
 * project plans and renders exactly as before.
 */
class VisualEngineV2
{
    public const TEMPLATE = 'scene_v2';

    /** @var array<string,array<string,mixed>> */
    private array $digests = [];

    /** @var array<string,list<array<string,mixed>>> */
    private array $checked = [];

    /** @param null|Closure(list<string>,string,array<string,string>,int):array{code:int,out:string,err:string} $runner (cmd, cwd, env, timeout) replaced in tests */
    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness(), private readonly ?Closure $runner = null)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('video_generation.features.visual_engine_v2', false);
    }

    /**
     * The drawing modes a v2 visual style allows (whiteboard, 2d, 3d), or null when the style is not a v2 style.
     *
     * @return null|list<string>
     */
    public static function modes(array $config): ?array
    {
        $styles = (array) config('video_generation.visual_engine_v2.styles', []);
        $style = (string) ($config['visualStyle'] ?? '');

        return isset($styles[$style]) ? array_values(array_map('strval', (array) $styles[$style])) : null;
    }

    /** Does this project plan and render with the v2 engine? */
    public static function active(array $config): bool
    {
        return self::enabled() && self::modes($config) !== null;
    }

    public static function isScene(array $scene): bool
    {
        return ($scene['visual']['template'] ?? '') === self::TEMPLATE;
    }

    /** @param list<array<string,mixed>> $scenes */
    public static function hasScenes(array $scenes): bool
    {
        foreach ($scenes as $s) {
            if (self::isScene((array) $s)) {
                return true;
            }
        }

        return false;
    }

    /** Scene roles that revisit what was taught instead of teaching it (their concept ids do not count as a second lesson). */
    public static function isRevisiting(array $scene): bool
    {
        return in_array((string) ($scene['role'] ?? ''), ['practice', 'recap', 'worked_example'], true);
    }

    /**
     * The template name the voice analysis reads a scene's job from (opening, quiz, recap get their own delivery). A v2 scene has no legacy
     * template, so its role stands in; any other scene keeps its own template.
     */
    public static function voiceTemplate(array $scene): string
    {
        $template = (string) ($scene['visual']['template'] ?? '');
        if ($template !== self::TEMPLATE) {
            return $template;
        }

        return ['hook' => 'concept_intro', 'practice' => 'knowledge_check', 'recap' => 'recap'][(string) ($scene['role'] ?? '')] ?? self::TEMPLATE;
    }

    /** Extra voice-analysis fields for a v2 practice scene: it may hold a thinking pause longer than the usual 1.5 s. Empty for every other scene. */
    public static function voiceLimits(array $scene): array
    {
        if (!self::isScene($scene) || ($scene['role'] ?? '') !== 'practice') {
            return [];
        }

        return ['maxPauseMs' => max(1500, (int) config('video_generation.visual_engine_v2.max_think_pause_ms', 9000))];
    }

    public function dir(): string
    {
        return (string) config('video_generation.engine.dir');
    }

    /** Are the engine's planner files deployed? (Does not start Node.) */
    public function available(): bool
    {
        return is_file($this->dir() . '/scripts/v2-plan.mjs') && is_file($this->dir() . '/src/v2/scene-validate.ts');
    }

    /**
     * The catalogue for a style, as prompt text. `brief` is the short form (one line per component) used where the full parameter shapes are not needed.
     *
     * @return array{text:string,components:list<string>,layouts:string,atHelp:string}
     */
    public function digest(array $config, bool $brief = false): array
    {
        $modes = self::modes($config) ?? ['whiteboard', '2d'];
        $key = implode(',', $modes) . ($brief ? ':brief' : '');

        return $this->digests[$key] ??= $this->run('digest', ['modes' => $modes, 'script' => 'latin', 'brief' => $brief]) + ['text' => '', 'components' => [], 'layouts' => '', 'atHelp' => ''];
    }

    /**
     * Plan issues for the v2 scenes among $scenes, in the validator's issue shape. Never throws: a checker that cannot run is one error saying so, because
     * a v2 scene that was not checked must not be approved.
     *
     * @param list<array<string,mixed>> $scenes plan scenes (id, narration, visual.params)
     * @param null|list<string> $modes the style's drawing modes; null = the engine default
     * @return list<array<string,mixed>>
     */
    public function check(array $scenes, ?array $modes = null): array
    {
        $items = [];
        $titles = [];
        foreach ($scenes as $s) {
            if (!self::isScene((array) $s)) {
                continue;
            }
            $id = (string) $s['id'];
            $items[] = ['id' => $id, 'narration' => (string) ($s['narration'] ?? ''), 'sentences' => Narration::sentences((string) ($s['narration'] ?? '')), 'scene' => (object) ($s['visual']['params'] ?? [])];
            $titles[$id] = $id;
        }
        if ($items === []) {
            return [];
        }
        $memo = sha1(json_encode([$items, $modes]));
        if (!isset($this->checked[$memo])) {
            try {
                $out = $this->run('check', ['items' => $items, 'modes' => $modes ?? ['whiteboard', '2d', '3d'], 'maxPanels' => (int) config('video_generation.visual_engine_v2.max_panels', 4)]);
                $issues = [];
                foreach ((array) ($out['results'] ?? []) as $r) {
                    $id = (string) ($r['id'] ?? '');
                    foreach ((array) ($r['issues'] ?? []) as $i) {
                        $error = ($i['level'] ?? 'error') === 'error';
                        $issues[] = [
                            'code' => $error ? 'v2_visual' : 'v2_visual_hint', 'severity' => $error ? 'error' : 'warning', 'scene' => $id,
                            'message' => 'Scene ' . $id . ' visual "' . mb_substr((string) ($i['path'] ?? ''), 0, 90) . '": ' . mb_substr((string) ($i['message'] ?? ''), 0, 260),
                        ];
                    }
                }
            } catch (RuntimeException $e) {
                $issues = [['code' => 'v2_unchecked', 'severity' => 'error', 'scene' => null, 'message' => 'The visual scenes could not be checked: ' . $e->getMessage()]];
            }
            $this->checked[$memo] = $issues;
        }

        return $this->checked[$memo];
    }

    /**
     * Resolve the `say` time references of one scene against the words the voice spoke.
     *
     * @param array<string,mixed> $scene the SceneV2 parameters
     * @param list<array{text:string,tokens?:list<array<string,mixed>>}> $sentences the scene's spoken sentences with their display tokens
     * @return array{scene:array<string,mixed>,report:list<array<string,mixed>>}
     */
    public function bind(string $id, array $scene, array $sentences): array
    {
        $out = $this->run('bind', ['items' => [['id' => $id, 'scene' => (object) $scene, 'sentences' => array_map(fn ($s) => ['text' => (string) ($s['text'] ?? ''), 'tokens' => array_values((array) ($s['tokens'] ?? []))], $sentences)]]]);
        $r = (array) (($out['results'] ?? [])[0] ?? []);
        if (!isset($r['scene']) || !is_array($r['scene'])) {
            throw new RuntimeException('The engine did not return the bound scene.');
        }

        return ['scene' => $r['scene'], 'report' => array_values((array) ($r['report'] ?? []))];
    }

    /**
     * @param array<string,mixed> $request
     * @return array<string,mixed>
     */
    private function run(string $command, array $request): array
    {
        if (!$this->available()) {
            throw new RuntimeException('the visual engine is not deployed at VIDEO_ENGINE_DIR');
        }
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'v2plan-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('no temporary folder');
        }
        $in = $dir . DIRECTORY_SEPARATOR . 'in.json';
        $out = $dir . DIRECTORY_SEPARATOR . 'out.json';
        try {
            file_put_contents($in, json_encode($request, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $cmd = [$this->readiness->node(), 'scripts/v2-plan.mjs', $command, $in, $out];
            $timeout = (int) config('video_generation.visual_engine_v2.timeout_seconds', 60);
            $res = $this->runner ? ($this->runner)($cmd, $this->dir(), $this->readiness->env(), $timeout) : $this->exec($cmd, $timeout);
            if ($res['code'] !== 0 || !is_file($out)) {
                throw new RuntimeException('the engine planner failed: ' . mb_substr(trim($res['err'] ?: $res['out']), 0, 160));
            }
            $json = json_decode((string) file_get_contents($out), true);
            if (!is_array($json)) {
                throw new RuntimeException('the engine planner gave an unreadable answer');
            }

            return $json;
        } finally {
            @unlink($in);
            @unlink($out);
            @rmdir($dir);
        }
    }

    /**
     * @param list<string> $cmd
     * @return array{code:int,out:string,err:string}
     */
    private function exec(array $cmd, int $timeout): array
    {
        try {
            $p = new Process($cmd, $this->dir(), $this->readiness->env());
            $p->setTimeout($timeout);
            $p->run();

            return ['code' => (int) $p->getExitCode(), 'out' => $p->getOutput(), 'err' => $p->getErrorOutput()];
        } catch (\Throwable $e) {
            return ['code' => 1, 'out' => '', 'err' => $e->getMessage()];
        }
    }
}
