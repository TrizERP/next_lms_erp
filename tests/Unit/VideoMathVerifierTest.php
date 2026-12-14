<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\MathVerifier;
use App\Services\VideoGeneration\MathVerifyException;
use App\Services\VideoGeneration\PlanValidator;
use Tests\Support\VideoEngineTestCase;

/**
 * Universal video engine, Phase 1: MathVerifier and the plan validator's maths check. No database, no network, no Node: the maths CLI is replaced by
 * a scripted runner that answers in the CLI's documented envelope.
 */
class VideoMathVerifierTest extends VideoEngineTestCase
{
    /** @var list<array{cmd:list<string>,cwd:string,env:array<string,string>,stdin:string,timeout:int}> */
    private array $runs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->runs = [];
        mkdir($this->sandbox . '/edu-core/bin', 0777, true);
        file_put_contents($this->sandbox . '/edu-core/bin/math-verify.mjs', '// test double');
        config(['video_generation.edu_core_dir' => $this->sandbox . '/edu-core']);
    }

    /** A runner that answers like the CLI: scan_text finds "A = B" claims and judges them with a tiny table. */
    private function cli(): \Closure
    {
        return function (array $cmd, string $cwd, array $env, string $stdin, int $timeout) {
            $this->runs[] = compact('cmd', 'cwd', 'env', 'stdin', 'timeout');
            $results = [];
            foreach (json_decode($stdin, true)['requests'] as $r) {
                $res = ['id' => $r['id']];
                if ($r['type'] === 'scan_text') {
                    $claims = [];
                    foreach ([['2 + 3 = 5', 'verified', 'both sides are exactly 5'], ['2 + 3 = 6', 'refuted', '2 + 3 is exactly 5, not 6'], ['pi = 3.14', 'unknown', 'irrational'], ['x + 2', 'not_a_claim', 'no relation']] as [$src, $status, $reason]) {
                        $at = mb_strpos($r['text'], $src);
                        if ($at !== false) {
                            $claims[] = ['start' => $at, 'end' => $at + mb_strlen($src), 'source' => $src, 'status' => $status, 'reason' => $reason];
                        }
                    }
                    $res['claims'] = $claims;
                } else {
                    $res += ['status' => 'ok', 'echo' => $r];
                }
                $results[] = $res;
            }

            return ['code' => 0, 'out' => json_encode(['results' => $results]), 'err' => ''];
        };
    }

    private function verifier(?\Closure $runner = null): MathVerifier
    {
        return new MathVerifier(new EngineReadiness(), $runner ?? $this->cli());
    }

    // ---- MathVerifier -------------------------------------------------------------------------------------------------------------

    public function test_each_method_sends_the_documented_request(): void
    {
        $v = $this->verifier();
        $this->assertSame(['id' => 'r1', 'type' => 'evaluate', 'expr' => '1/3 + 1/6'], $v->evaluate('1/3 + 1/6')['echo']);
        $this->assertSame(['id' => 'r1', 'type' => 'equals', 'a' => '2(x+1)', 'b' => '2x+2'], $v->equals('2(x+1)', '2x+2')['echo']);
        $this->assertSame(['id' => 'r1', 'type' => 'steps', 'kind' => 'equation', 'steps' => ['2x = 6', 'x = 3'], 'variable' => 'x'], $v->steps(['2x = 6', 'x = 3'], 'equation', 'x')['echo']);
        $this->assertSame(['id' => 'r1', 'type' => 'steps', 'kind' => 'expression', 'steps' => ['1+1', '2']], $v->steps(['1+1', '2'])['echo']);
        $this->assertSame(['id' => 'r1', 'type' => 'solve', 'equation' => '2x = 6', 'variable' => 'x'], $v->solve('2x = 6', 'x')['echo']);
        $this->assertSame(['id' => 'r1', 'type' => 'analyse', 'expr' => '3/4'], $v->analyse('3/4')['echo']);
        $this->assertCount(6, $this->runs, 'one process per call here');
    }

    public function test_the_checker_is_run_with_node_from_the_edu_core_folder(): void
    {
        $this->verifier()->evaluate('1+1');

        $run = $this->runs[0];
        $this->assertSame($this->sandbox . '/edu-core/bin/math-verify.mjs', $run['cmd'][1]);
        $this->assertSame($this->sandbox . '/edu-core', $run['cwd']);
        $this->assertGreaterThanOrEqual(5, $run['timeout']);
        $this->assertSame(['requests'], array_keys(json_decode($run['stdin'], true)));
    }

    public function test_scan_text_returns_normalised_claims_and_keeps_native_script(): void
    {
        $claims = $this->verifier()->scanText('यहाँ 2 + 3 = 6 लिखा है', 'hi-IN');

        $this->assertSame([['start' => 5, 'end' => 14, 'source' => '2 + 3 = 6', 'status' => 'refuted', 'reason' => '2 + 3 is exactly 5, not 6']], $claims);
        $sent = json_decode($this->runs[0]['stdin'], true)['requests'][0];
        $this->assertSame(['id' => 's1', 'type' => 'scan_text', 'text' => 'यहाँ 2 + 3 = 6 लिखा है', 'lang' => 'hi-IN'], $sent);
        $this->assertStringContainsString('यहाँ', $this->runs[0]['stdin'], 'unicode is sent as it is');
    }

    public function test_many_texts_share_one_process_and_empty_ones_are_not_sent(): void
    {
        $out = $this->verifier()->scanTexts(['a' => 'It is 2 + 3 = 5.', 'b' => '   ', 'c' => 'No maths here.', 'd' => 'Wrong: 2 + 3 = 6.'], 'en-IN');

        $this->assertCount(1, $this->runs);
        $this->assertCount(3, json_decode($this->runs[0]['stdin'], true)['requests']);
        $this->assertSame(['a', 'b', 'c', 'd'], array_keys($out));
        $this->assertSame('verified', $out['a'][0]['status']);
        $this->assertSame([], $out['b']);
        $this->assertSame([], $out['c']);
        $this->assertSame('refuted', $out['d'][0]['status']);
    }

    public function test_a_large_batch_is_split_into_a_few_processes_and_merged(): void
    {
        $requests = [];
        for ($i = 1; $i <= 900; $i++) {
            $requests[] = ['type' => 'evaluate', 'expr' => $i . '+1'];
        }
        $results = $this->verifier()->batch($requests);

        $this->assertCount(3, $this->runs);
        $this->assertCount(900, $results);
        $this->assertSame('900+1', $results['r900']['echo']['expr']);
    }

    public function test_the_checker_failing_is_a_short_safe_error(): void
    {
        $cases = [
            [['code' => 2, 'out' => '', 'err' => 'SyntaxError at C:\\secret\\path'], 'rejected the request'],
            [['code' => 1, 'out' => 'stack trace /home/x', 'err' => 'boom'], 'failed to run'],
            [['code' => 124, 'out' => '', 'err' => ''], 'timed out'],
            [['code' => 0, 'out' => 'not json', 'err' => ''], 'unreadable'],
            [['code' => 0, 'out' => '{"results":{"r1":{}}}', 'err' => ''], 'unexpected answer'],
            [['code' => 0, 'out' => '{"results":[{"nope":1}]}', 'err' => ''], 'unexpected answer'],
            [['code' => 0, 'out' => '{"results":[{"id":"other"}]}', 'err' => ''], 'incomplete answer'],
            [['code' => 0, 'out' => '[]', 'err' => ''], 'unexpected answer'],
        ];
        foreach ($cases as [$answer, $needle]) {
            try {
                $this->verifier(fn () => $answer)->evaluate('1+1');
                $this->fail('Expected a failure for ' . $needle);
            } catch (MathVerifyException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
                $this->assertStringNotContainsString('secret', $e->getMessage());
                $this->assertStringNotContainsString('/home', $e->getMessage());
                $this->assertStringNotContainsString('boom', $e->getMessage());
            }
        }
    }

    public function test_a_missing_checker_is_reported_without_starting_node(): void
    {
        config(['video_generation.edu_core_dir' => $this->sandbox . '/nowhere']);
        $v = new MathVerifier();

        $this->assertFalse($v->available());
        $this->expectException(MathVerifyException::class);
        $this->expectExceptionMessage('not deployed');
        $v->evaluate('1+1');
    }

    // ---- PlanValidator ------------------------------------------------------------------------------------------------------------

    private function brief(): array
    {
        return ['concepts' => [], 'outcomes' => [], 'textbook' => 'text', 'evidence_text' => '', 'level' => ['avg_sentence_words' => 14], 'grade' => '7', 'curriculum' => ['name' => 'x', 'excerpt' => '']];
    }

    /** @return array<string,mixed> */
    private function scene(string $id, string $narration, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'title' => 'Scene ' . $id, 'narration' => $narration, 'concept_ids' => [], 'on_screen_text' => [],
            'visual' => ['template' => 'recap', 'description' => 'd', 'params' => [], 'animation_sequence' => [['at_sentence' => 1, 'action' => 'show']]],
        ];
    }

    private function mathIssues(array $plan, ?\Closure $runner = null): array
    {
        $validator = new PlanValidator(new \App\Services\VideoGeneration\ChapterBrief(), $this->verifier($runner));

        return array_values(array_filter($validator->validate($plan, $this->brief())['issues'], fn ($i) => str_starts_with($i['code'], 'math') || $i['code'] === 'wrong_maths'));
    }

    public function test_with_the_flag_off_the_checker_is_never_started_but_written_arithmetic_is_still_recomputed(): void
    {
        $plan = ['scenes' => [$this->scene('s1', 'Here 2 + 3 = 6 is said in the narration of this scene and it goes on for a while longer than twenty words so that nothing else complains today.'), $this->scene('s2', 'Here 2 + 3 = 5 is said in the narration of this scene and it goes on for a while longer than twenty words so that nothing else complains today.')]];

        $issues = $this->mathIssues($plan);
        $this->assertCount(1, $issues, 'only the wrong equation is reported, once');
        $this->assertSame('math_error', $issues[0]['code']);
        $this->assertSame('s1', $issues[0]['scene']);
        $this->assertSame([], $this->runs, 'the claim checker (Node) is never started while its flag is off');
    }

    public function test_a_refuted_claim_is_an_error_in_plain_words_and_nothing_else_is_reported(): void
    {
        config(['video_generation.features.math_verify' => true]);
        $plan = ['scenes' => [
            $this->scene('s1', 'Here 2 + 3 = 6 is said in the narration of this scene and it goes on for a while longer than twenty words so that nothing else complains today.'),
            $this->scene('s2', 'This one is right: 2 + 3 = 5 and the value of pi = 3.14 is only approximate, so the checker cannot decide it and says nothing about it at all.'),
            $this->scene('s3', 'An expression such as x + 2 is not a claim, and a sentence with no maths at all is never checked by the exact arithmetic engine in any way.'),
        ]];

        $issues = $this->mathIssues($plan);

        $this->assertCount(1, $issues);
        $this->assertSame('wrong_maths', $issues[0]['code']);
        $this->assertSame('error', $issues[0]['severity']);
        $this->assertSame('s1', $issues[0]['scene']);
        $this->assertSame('2 + 3 = 6', $issues[0]['claim']);
        $this->assertStringContainsString('Scene s1 narration has a maths claim that is wrong: "2 + 3 = 6". 2 + 3 is exactly 5, not 6.', $issues[0]['message']);
        $this->assertCount(1, $this->runs, 'every scene is checked in one process');
    }

    public function test_title_on_screen_text_and_visual_text_are_checked_too(): void
    {
        config(['video_generation.features.math_verify' => true]);
        $s = $this->scene('s1', 'A plain narration without any equation in it, only words, long enough to pass the length check of the validator for a scene today.', [
            'title' => 'Why 2 + 3 = 6?',
            'on_screen_text' => ['Remember: 2 + 3 = 6', 'fine'],
        ]);
        $s['visual']['params'] = ['steps' => ['first 2 + 3 = 6', 'second'], 'side' => ['heading' => 'ok', 'items' => ['2 + 3 = 6']]];

        $labels = array_map(fn ($i) => $i['message'], $this->mathIssues(['scenes' => [$s]]));

        $this->assertCount(4, $labels);
        $this->assertStringContainsString('title has a maths claim', implode(' ', $labels));
        $this->assertStringContainsString('on-screen text has a maths claim', implode(' ', $labels));
        $this->assertStringContainsString('visual text has a maths claim', implode(' ', $labels));
    }

    public function test_a_checker_that_cannot_run_never_fails_the_plan(): void
    {
        config(['video_generation.features.math_verify' => true]);
        $plan = ['scenes' => [$this->scene('s1', 'Here 2 + 3 = 6 is said in the narration of this scene and it goes on for a while longer than twenty words so that nothing else complains today.')]];

        $issues = $this->mathIssues($plan, fn () => ['code' => 1, 'out' => '', 'err' => 'crash']);

        $this->assertCount(1, $issues);
        $this->assertSame('math_unchecked', $issues[0]['code']);
        $this->assertSame('info', $issues[0]['severity'], 'info is report only and is not shown to the teacher or repaired');
    }

    public function test_repeated_validation_passes_run_the_checker_once_per_text(): void
    {
        config(['video_generation.features.math_verify' => true]);
        $validator = new PlanValidator(new \App\Services\VideoGeneration\ChapterBrief(), $this->verifier());
        $plan = ['scenes' => [$this->scene('s1', 'Here 2 + 3 = 6 is said in the narration of this scene and it goes on for a while longer than twenty words so that nothing else complains today.')]];

        $first = $validator->validate($plan, $this->brief());
        $second = $validator->validate($plan, $this->brief());

        $this->assertSame($first['issues'], $second['issues']);
        $this->assertCount(1, $this->runs, 'one process for the first pass, nothing for the second');
        $plan['scenes'][0]['narration'] = 'Now the narration says something else that is long enough to keep the validator happy about the length of the scene for the test today.';
        $validator->validate($plan, $this->brief());
        $this->assertCount(2, $this->runs, 'only the changed text is sent');
        $this->assertCount(1, json_decode($this->runs[1]['stdin'], true)['requests']);
    }

    public function test_the_plan_language_is_sent_to_the_checker(): void
    {
        config(['video_generation.features.math_verify' => true]);
        $plan = ['language' => 'Hindi', 'scenes' => [$this->scene('s1', 'Something about 2 + 3 = 5 in the narration of the scene, long enough to count for the test of the validator today and tomorrow.')]];

        $this->mathIssues($plan);

        $requests = json_decode($this->runs[0]['stdin'], true)['requests'];
        $this->assertSame('hi-IN', $requests[0]['lang']);
    }
}
