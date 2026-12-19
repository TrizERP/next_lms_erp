<?php

namespace Tests\Unit\Evaluation;

use App\Jobs\EvaluateAnswerSheetJob;
use App\Jobs\IdentifyAnswerSheetJob;
use App\Services\Evaluation\ExamEvaluationWorker;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ExamEvaluationWorkerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(ExamEvaluationWorker::HEARTBEAT_KEY);
        Cache::forget(ExamEvaluationWorker::LAUNCH_KEY);
    }

    public function test_uses_inline_sync_when_default_queue_is_sync(): void
    {
        config(['queue.default' => 'sync']);

        $this->assertSame('sync', ExamEvaluationWorker::connection());

        $status = ExamEvaluationWorker::status();
        $this->assertSame('inline', $status['state']);
        $this->assertTrue($status['running']);
        $this->assertFalse($status['can_start']);
    }

    public function test_jobs_bind_to_dedicated_exam_evaluation_connection_and_queue(): void
    {
        config(['queue.default' => 'database']);

        $identify = new IdentifyAnswerSheetJob(99);
        $evaluate = new EvaluateAnswerSheetJob(99);

        $this->assertSame('exam_evaluation', $identify->connection);
        $this->assertSame('exam-evaluation', $identify->queue);
        $this->assertSame('exam_evaluation', $evaluate->connection);
        $this->assertSame('exam-evaluation', $evaluate->queue);
    }

    public function test_status_detects_idle_busy_starting_and_not_detected_states(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.exam_evaluation.queue' => 'exam-evaluation',
            'queue.connections.exam_evaluation.retry_after' => 660,
        ]);

        $now = 1_700_000_000;

        // No heartbeat and no launch lock -> not_detected
        $empty = ExamEvaluationWorker::status($now);
        $this->assertSame('not_detected', $empty['state']);
        $this->assertFalse($empty['running']);
        $this->assertTrue($empty['can_start']);

        // Launch lock held -> starting
        Cache::put(ExamEvaluationWorker::LAUNCH_KEY, 1, 15);
        $starting = ExamEvaluationWorker::status($now);
        $this->assertSame('starting', $starting['state']);
        $this->assertFalse($starting['can_start']);
        Cache::forget(ExamEvaluationWorker::LAUNCH_KEY);

        // Fresh idle heartbeat -> active
        Cache::put(ExamEvaluationWorker::HEARTBEAT_KEY, ['at' => $now - 10, 'busy' => false], 300);
        $active = ExamEvaluationWorker::status($now);
        $this->assertSame('active', $active['state']);
        $this->assertTrue($active['running']);
        $this->assertFalse($active['can_start']);

        // Stale idle heartbeat (>60s) -> not_detected
        Cache::put(ExamEvaluationWorker::HEARTBEAT_KEY, ['at' => $now - 120, 'busy' => false], 300);
        $stale = ExamEvaluationWorker::status($now);
        $this->assertSame('not_detected', $stale['state']);

        // Busy heartbeat within busy window -> busy
        Cache::put(ExamEvaluationWorker::HEARTBEAT_KEY, ['at' => $now - 300, 'busy' => true], 900);
        $busy = ExamEvaluationWorker::status($now);
        $this->assertSame('busy', $busy['state']);
        $this->assertTrue($busy['running']);
    }

    public function test_ensure_running_is_noop_during_unit_tests(): void
    {
        config(['queue.default' => 'database']);

        $this->assertNull(ExamEvaluationWorker::ensureRunning());
    }
}
