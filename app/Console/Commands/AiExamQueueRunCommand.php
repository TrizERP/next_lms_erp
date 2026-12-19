<?php

namespace App\Console\Commands;

use App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dedicated fast runner for an institute's Exam & Assessment chapter queue.
 *
 * Keeps prioritized and newly started Exam & Assessment chapters running back-to-back without waiting on
 * multi-module polling intervals in `ai:pipeline-worker`.
 */
class AiExamQueueRunCommand extends Command
{
    protected $signature = 'ai:exam-queue-run {inst : Sub-institute ID whose chapter queue should advance}';

    protected $description = 'Immediately process an institute Exam & Assessment chapter queue until idle or waiting';

    public function handle(ExamAssessmentSequencePipeline $pipeline): int
    {
        @set_time_limit(0);

        $inst = (int) $this->argument('inst');
        if ($inst <= 0) {
            $this->error('A positive institute ID is required.');

            return self::FAILURE;
        }

        $runnerLock = Cache::lock("ai_exam_queue_runner:{$inst}", 3600);
        if (! $runnerLock->get()) {
            return self::SUCCESS;
        }

        try {
            $turns = 0;
            while ($pipeline->hasRunningQueueFor($inst) && $turns < 500) {
                $turns++;
                try {
                    $pipeline->advanceQueue($inst);
                } catch (Throwable $e) {
                    Log::warning("Exam queue runner failed for institute {$inst}: " . $e->getMessage());
                    break;
                }

                if (! $pipeline->hasRunningQueueFor($inst)) {
                    break;
                }

                usleep(100000);
            }
        } finally {
            optional($runnerLock)->release();
        }

        return self::SUCCESS;
    }
}
