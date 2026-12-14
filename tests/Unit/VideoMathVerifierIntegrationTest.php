<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\EngineReadiness;
use App\Services\VideoGeneration\MathVerifier;
use Tests\Support\VideoEngineTestCase;

/**
 * Universal video engine, Phase 1: MathVerifier against the REAL edu-core Node CLI (no scripted runner). Skipped when edu-core is not reachable
 * (set EDU_CORE_DIR or keep the sibling checkout layout). No database, no network.
 */
class VideoMathVerifierIntegrationTest extends VideoEngineTestCase
{
    private function realVerifier(): MathVerifier
    {
        $dir = (string) (getenv('EDU_CORE_DIR') ?: dirname(base_path(), 2) . '/next/lms_k12/edu-core');
        if (!is_file($dir . '/bin/math-verify.mjs')) {
            $this->markTestSkipped('edu-core is not available here.');
        }
        config(['video_generation.edu_core_dir' => $dir]);

        return new MathVerifier(new EngineReadiness());
    }

    public function test_the_real_cli_judges_claims_exactly(): void
    {
        $v = $this->realVerifier();
        $claims = $v->scanText('Now 3/4 + 2/3 = 5/7 and 1/2 ÷ 3/4 = 2/3 and 5 - (-3) = 8. See Chapter 1.2 and 5-10 minutes.');
        $byStatus = [];
        foreach ($claims as $c) {
            $byStatus[$c['source']] = $c['status'];
        }
        $this->assertSame('refuted', $byStatus['3/4 + 2/3 = 5/7']);
        $this->assertSame('verified', $byStatus['1/2 ÷ 3/4 = 2/3']);
        $this->assertSame('verified', $byStatus['5 - (-3) = 8']);
        $this->assertCount(3, $claims, 'prose such as "Chapter 1.2" and "5-10 minutes" is not maths');
    }

    public function test_the_real_cli_evaluates_and_checks_steps(): void
    {
        $v = $this->realVerifier();
        $this->assertSame('17/12', $v->evaluate('3/4 + 2/3')['value']['text']);
        $ok = $v->steps(['2x + 3 = 11', '2x = 8', 'x = 4'], 'equation');
        $this->assertSame('verified', $ok['status']);
        $bad = $v->steps(['2x + 3 = 11', '2x = 8', 'x = 3'], 'equation');
        $this->assertSame('refuted', $bad['status']);
    }
}
