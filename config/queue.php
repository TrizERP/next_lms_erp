<?php

// How long a worker may hold a job before the queue decides it has died and hands the
// job to ANOTHER worker ("retry_after" for database and redis, the job TTR for beanstalkd).
//
// It has to be longer than the slowest job's `$timeout`, or a job that is still running
// gets delivered a second time and runs twice. Exam answer-sheet evaluation times out at
// 600s, so where it runs set QUEUE_RETRY_AFTER=660 (timeout + a minute's margin, which is
// also how long its overlap lock is held). Unset, the old value of 90 stays, so nothing
// changes for a deployment that does not opt in.
//
// One value, read once, applied to whichever of these drivers is actually in use: it used
// to reach only "database", so QUEUE_CONNECTION=redis silently ignored it. The price of a
// longer value is slower recovery from a worker that crashed mid-job: that job sits
// invisible for the whole interval before anyone retries it. SQS has no such setting here;
// its visibility timeout belongs to the queue itself (set it above the longest job timeout
// in AWS). See docs/EXAM_EVALUATION_DEPLOYMENT_RUNBOOK.md.
//
// Anything that is not a positive number (a typo, an empty value, 0) falls back to 90
// rather than being used: zero or one second would redeliver every job the instant it was
// picked up, which is far worse than the old default.
$retryAfter = (int) env('QUEUE_RETRY_AFTER', 90);
$retryAfter = $retryAfter > 0 ? $retryAfter : 90;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Queue Connection Name
    |--------------------------------------------------------------------------
    |
    | Laravel's queue API supports an assortment of back-ends via a single
    | API, giving you convenient access to each back-end using the same
    | syntax for every one. Here you may define a default connection.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'sync'),

    /*
    |--------------------------------------------------------------------------
    | Queue Connections
    |--------------------------------------------------------------------------
    |
    | Here you may configure the connection information for each server that
    | is used by your application. A default configuration has been added
    | for each back-end shipped with Laravel. You are free to add more.
    |
    | Drivers: "sync", "database", "beanstalkd", "sqs", "redis", "null"
    |
    */

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => $retryAfter,
            'after_commit' => false,
        ],

        // Question Paper extraction. Same `jobs` table as `database`, but its own queue name and a
        // retry_after ABOVE the job's 900s timeout: with the default 90s a still-running extraction
        // would be handed to a second worker. A worker started with
        //   php artisan queue:work question_papers --queue=question-papers
        // runs only these jobs and never anything else waiting in `default`.
        'question_papers' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'question-papers',
            'retry_after' => 1000,
            'after_commit' => false,
        ],

        // AI generation pools. Same `jobs` table as every database connection here, but one queue (and so one worker pool) per kind
        // of work, so a 30-minute presentation draft never makes a 5-minute study document wait behind it.
        //
        //   ai_docs   App\Jobs\GenerateStudyDocumentJob   (revision notes, remedial class, classroom activities; job timeout 3600s)
        //   ai_decks  App\Jobs\GenerateCoursePresentationJob (presentation / story drafts; job timeout 7200s)
        //
        // retry_after is set ABOVE each pool's job timeout (by 300 s: the time a worker needs to be stopped after the timeout fires), so
        // a job a worker is still running is never handed to a second worker. It is only the LAST-RESORT recovery of a job whose
        // worker died: `php artisan ai:queue-recover` (every minute from the scheduler) finds such a job by its heartbeat within
        // minutes (config/ai_queue.php heartbeat_stale_seconds) instead of waiting out retry_after. Start workers with
        //   php artisan queue:work ai_docs  --queue=ai-docs  --sleep=3 --tries=1 --timeout=3600 --max-time=3600
        //   php artisan queue:work ai_decks --queue=ai-decks,course-presentation --sleep=3 --tries=1 --timeout=7200 --max-time=3600
        // (deploy/course-presentation/supervisor-ai-queues.conf). Restart them after every deploy and after AI provider settings change:
        // a long-lived worker keeps the AI configuration it read when it started.
        'ai_docs' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'ai-docs',
            'retry_after' => (int) env('AI_DOCS_RETRY_AFTER', 3900),     // job timeout 3600 + 300
            'after_commit' => false,
        ],

        'ai_decks' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'ai-decks',
            'retry_after' => (int) env('AI_DECKS_RETRY_AFTER', 7500),    // job timeout 7200 + 300
            'after_commit' => false,
        ],

        // LEGACY: the one shared queue study documents and presentation drafts used before the pools above. Nothing is dispatched
        // to it any more, but jobs already waiting in it keep their rows. The ai-decks worker also listens on it (second queue
        // name) until it is empty, so no waiting job is lost or has to be moved by hand. Remove this entry, and that queue name
        // from the worker command, once `select count(*) from jobs where queue = 'course-presentation'` is 0.
        // Video rendering has its own connection because its time limits differ from the study-document pool. The three limits must nest:
        //   engine process (VIDEO_ENGINE_TIMEOUT) < job timeout (+900 s: encode and storage) < retry_after (+300 s: the worker's stop time),
        // so a render a worker is still running is never handed to a second worker. Start the worker with
        //   php artisan queue:work ai_video --queue=ai-video --sleep=3 --tries=1 --timeout=<VIDEO_ENGINE_TIMEOUT + 900>
        'ai_video' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'ai-video',
            'retry_after' => (int) env('VIDEO_QUEUE_RETRY_AFTER', ((int) env('VIDEO_ENGINE_TIMEOUT', 7200)) + 1200),
            'after_commit' => false,
        ],

        // Exam answer-sheet evaluation (IdentifyAnswerSheetJob, EvaluateAnswerSheetJob).
        // Same `jobs` table as `database`, but its own queue so unrelated `default` jobs never
        // delay sheets and this worker never touches `default` or `pdf-extraction`.
        // retry_after sits above EvaluateAnswerSheetJob's 600s timeout (timeout + 60s margin).
        'exam_evaluation' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => env('EXAM_EVALUATION_QUEUE', 'exam-evaluation'),
            'retry_after' => (int) env('EXAM_EVALUATION_QUEUE_RETRY_AFTER', 660),
            'after_commit' => false,
        ],

        // Curriculum PDF extraction (lms_k12/pdf-engine). retry_after sits safely above job_timeout_seconds
        // (slot_wait_seconds + doc_timeout_ms / 1000 + overhead) so a still-running extraction is never redelivered.
        'pdf_extraction' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => env('PDF_ENGINE_QUEUE', 'pdf-extraction'),
            'retry_after' => (int) env(
                'PDF_ENGINE_QUEUE_RETRY_AFTER',
                max(
                    300,
                    (int) env(
                        'PDF_ENGINE_JOB_TIMEOUT_SECONDS',
                        ((int) max(0, (int) env('PDF_ENGINE_SLOT_WAIT_SECONDS', 300)))
                            + ((int) ceil(((int) env('PDF_ENGINE_DOC_TIMEOUT_MS', 1800000)) / 1000))
                            + 180
                    )
                ) + 300
            ),
            'after_commit' => false,
        ],

        'course_presentation' => [
            'driver' => 'database',
            'table' => 'jobs',
            'queue' => 'course-presentation',
            'retry_after' => 7300,
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => 'localhost',
            'queue' => 'default',
            'retry_after' => $retryAfter,
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => $retryAfter,
            'block_for' => null,
            'after_commit' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Failed Queue Jobs
    |--------------------------------------------------------------------------
    |
    | These options configure the behavior of failed queue job logging so you
    | can control which database and table are used to store the jobs that
    | have failed. You may change them to any database / table you wish.
    |
    */

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],

];
