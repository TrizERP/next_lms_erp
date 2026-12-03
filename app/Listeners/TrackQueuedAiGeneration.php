<?php

namespace App\Listeners;

use App\Jobs\GenerateCoursePresentationJob;
use App\Jobs\GenerateStudyDocumentJob;
use App\Services\Queue\GenerationRunTracker;
use Illuminate\Queue\Events\JobQueued;
use Throwable;

/**
 * Creates a generation's tracking row when its job is REALLY pushed to the queue.
 *
 * JobQueued is raised only after the push. A dispatch that the ShouldBeUnique lock drops (the same document asked for twice) never
 * reaches the queue and never raises it, so a duplicate dispatch cannot create a second run; a job released for a retry is not pushed
 * again either, so a retry keeps its run. Anything that goes wrong here is swallowed: it must never fail a dispatch.
 */
class TrackQueuedAiGeneration
{
    public function __construct(private readonly GenerationRunTracker $tracker)
    {
    }

    public function handle(JobQueued $event): void
    {
        try {
            $job = $event->job;

            if (! $job instanceof GenerateStudyDocumentJob && ! $job instanceof GenerateCoursePresentationJob && ! $job instanceof \App\Jobs\GenerateChapterAssessmentJob) {
                return;
            }

            $uuid = null;

            try {
                $uuid = $event->payload()['uuid'] ?? null;
            } catch (Throwable) {
            }

            $this->tracker->queued($job->runContext(), $event->id, is_string($uuid) ? $uuid : null);
        } catch (Throwable) {
        }
    }
}
