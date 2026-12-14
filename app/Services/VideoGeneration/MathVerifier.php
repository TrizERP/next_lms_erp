<?php

namespace App\Services\VideoGeneration;

use Closure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Exact maths checks for the video plan, done by edu-core (`edu-core/bin/math-verify.mjs`, Node, no network, no floating point).
 *
 * The CLI takes {"requests":[{"id":"r1","type":"evaluate|equals|steps|solve|analyse|scan_text", ...}]} on stdin and answers
 * {"results":[{"id":"r1", ...}]} on stdout, so any number of checks share one process. A per-request failure is part of its result; this class
 * throws MathVerifyException (short, safe message) only when the checker as a whole could not answer.
 *
 * A verdict is one of: verified, refuted (provably false with exact arithmetic), unknown (cannot decide). Only `refuted` is ever a reason to reject
 * anything; the callers treat the rest as "no objection".
 */
class MathVerifier
{
    /** Requests per process: the CLI answers 500 in under two seconds, and one stdin payload stays small. */
    private const CHUNK = 400;

    /** Longest text sent for scanning (characters); a scene's narration is a few hundred words. */
    private const MAX_TEXT = 20000;

    /** @param null|Closure(list<string>,string,array<string,string>,string,int):array{code:int,out:string,err:string} $runner (cmd, cwd, env, stdin, timeout) replaced in tests */
    public function __construct(private readonly EngineReadiness $readiness = new EngineReadiness(), private readonly ?Closure $runner = null)
    {
    }

    /** Is the plan checker switched on? */
    public static function enabled(): bool
    {
        return (bool) config('video_generation.features.math_verify', false);
    }

    public function dir(): string
    {
        return (string) config('video_generation.edu_core_dir');
    }

    public function script(): string
    {
        return $this->dir() . '/bin/math-verify.mjs';
    }

    /** Is the CLI deployed? (Does not start Node.) */
    public function available(): bool
    {
        return is_file($this->script());
    }

    /** The exact value of an expression. @return array<string,mixed> {status:'ok',value:{num,den,text,decimal}} or {status:'error',error:{code,message,pos}} */
    public function evaluate(string $expr): array
    {
        return $this->one(['type' => 'evaluate', 'expr' => $expr]);
    }

    /** Are two expressions equal? @return array<string,mixed> a verdict {status:verified|refuted|unknown,reason,...} */
    public function equals(string $a, string $b): array
    {
        return $this->one(['type' => 'equals', 'a' => $a, 'b' => $b]);
    }

    /**
     * Is each step of a worked solution equivalent to the one before it?
     *
     * @param list<string> $steps
     * @param 'expression'|'equation'|'inequality' $kind
     * @return array<string,mixed>
     */
    public function steps(array $steps, string $kind = 'expression', ?string $variable = null): array
    {
        return $this->one(['type' => 'steps', 'kind' => $kind, 'steps' => array_values(array_map('strval', $steps))] + ($variable !== null ? ['variable' => $variable] : []));
    }

    /** The exact solution of a linear equation. @return array<string,mixed> */
    public function solve(string $equation, string $variable): array
    {
        return $this->one(['type' => 'solve', 'equation' => $equation, 'variable' => $variable]);
    }

    /** What an expression is made of (kind, variables, number kinds, whether it can be evaluated). @return array<string,mixed> */
    public function analyse(string $expr): array
    {
        return $this->one(['type' => 'analyse', 'expr' => $expr]);
    }

    /**
     * Every maths claim in a piece of narration or on-screen text.
     *
     * @return list<array{start:int,end:int,source:string,status:string,reason:string}> status: verified | refuted | unknown | not_a_claim
     */
    public function scanText(string $text, string $lang = 'en-IN'): array
    {
        return $this->scanTexts(['t' => $text], $lang)['t'] ?? [];
    }

    /**
     * scanText() for many texts in one process.
     *
     * @param array<string,string> $texts by caller's key
     * @return array<string,list<array{start:int,end:int,source:string,status:string,reason:string}>> by the same key; a text with no maths has []
     */
    public function scanTexts(array $texts, string $lang = 'en-IN'): array
    {
        $requests = [];
        $keyOf = [];
        $n = 0;
        foreach ($texts as $key => $text) {
            $text = (string) $text;
            if (trim($text) === '') {
                continue;
            }
            $id = 's' . ++$n;
            $keyOf[$id] = (string) $key;
            $requests[] = ['id' => $id, 'type' => 'scan_text', 'text' => mb_substr($text, 0, self::MAX_TEXT), 'lang' => $lang];
        }
        $out = array_fill_keys(array_map('strval', array_keys($texts)), []);
        foreach ($this->batch($requests) as $id => $result) {
            $claims = [];
            foreach ((array) ($result['claims'] ?? []) as $c) {
                if (is_array($c) && isset($c['source'], $c['status'])) {
                    $claims[] = ['start' => (int) ($c['start'] ?? 0), 'end' => (int) ($c['end'] ?? 0), 'source' => (string) $c['source'], 'status' => (string) $c['status'], 'reason' => (string) ($c['reason'] ?? '')];
                }
            }
            $out[$keyOf[$id]] = $claims;
        }

        return $out;
    }

    /**
     * Runs requests in as few processes as possible. Requests without an "id" get one.
     *
     * @param list<array<string,mixed>> $requests
     * @return array<string,array<string,mixed>> result by request id
     */
    public function batch(array $requests): array
    {
        $prepared = [];
        foreach (array_values($requests) as $i => $r) {
            $prepared[] = ['id' => (string) ($r['id'] ?? 'r' . ($i + 1))] + $r;
        }
        $results = [];
        foreach (array_chunk($prepared, self::CHUNK) as $chunk) {
            foreach ($this->call($chunk) as $id => $result) {
                $results[$id] = $result;
            }
        }

        return $results;
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    private function one(array $request): array
    {
        $result = $this->batch([['id' => 'r1'] + $request])['r1'] ?? null;
        if (!is_array($result)) {
            throw new MathVerifyException('The maths checker did not answer this request.');
        }

        return $result;
    }

    /**
     * One process for one chunk. Strict: anything that is not the documented envelope is an error, never a guess.
     *
     * @param list<array<string,mixed>> $chunk
     * @return array<string,array<string,mixed>>
     */
    private function call(array $chunk): array
    {
        if ($this->runner === null && !$this->available()) {
            throw new MathVerifyException('The maths checker (edu-core) is not deployed on this server.');
        }
        try {
            $stdin = json_encode(['requests' => $chunk], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            throw new MathVerifyException('The maths checker request could not be built.');
        }
        $timeout = max(5, (int) config('video_generation.math_verify_timeout_seconds', 20));
        $res = $this->run([$this->readiness->node(), $this->script()], $this->dir(), $this->readiness->env(), $stdin, $timeout);
        if ($res['code'] === 124) {
            throw new MathVerifyException('The maths checker timed out.');
        }
        if ($res['code'] !== 0) {
            // Exit 2 = the request envelope was malformed; anything else = the checker itself failed. Neither message includes the checker's output.
            throw new MathVerifyException($res['code'] === 2 ? 'The maths checker rejected the request.' : 'The maths checker failed to run.');
        }
        try {
            $json = json_decode($res['out'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new MathVerifyException('The maths checker returned an unreadable answer.');
        }
        if (!is_array($json) || !isset($json['results']) || !is_array($json['results']) || !array_is_list($json['results'])) {
            throw new MathVerifyException('The maths checker returned an unexpected answer.');
        }
        $byId = [];
        foreach ($json['results'] as $r) {
            if (!is_array($r) || !isset($r['id']) || !is_scalar($r['id'])) {
                throw new MathVerifyException('The maths checker returned an unexpected answer.');
            }
            $byId[(string) $r['id']] = $r;
        }
        foreach ($chunk as $q) {
            if (!isset($byId[$q['id']])) {
                throw new MathVerifyException('The maths checker returned an incomplete answer.');
            }
        }

        return array_intersect_key($byId, array_flip(array_column($chunk, 'id')));
    }

    /**
     * @param list<string> $cmd
     * @param array<string,string> $env
     * @return array{code:int,out:string,err:string}
     */
    private function run(array $cmd, string $cwd, array $env, string $stdin, int $timeout): array
    {
        if ($this->runner) {
            return ($this->runner)($cmd, $cwd, $env, $stdin, $timeout);
        }
        try {
            $p = new Process($cmd, $cwd, $env);
            $p->setInput($stdin);
            $p->setTimeout($timeout);
            $p->run();

            return ['code' => (int) $p->getExitCode(), 'out' => $p->getOutput(), 'err' => $p->getErrorOutput()];
        } catch (ProcessTimedOutException) {
            return ['code' => 124, 'out' => '', 'err' => 'timeout'];
        } catch (\Throwable) {
            return ['code' => 1, 'out' => '', 'err' => 'start failure'];
        }
    }
}
