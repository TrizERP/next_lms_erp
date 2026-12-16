<?php

/**
 * Local standalone PDF engine configuration (lms_k12/pdf-engine).
 *
 * Used for curriculum PDFs uploaded through the Document Library.
 * Laravel remains responsible for auth, tenant isolation, storage, queueing, retries, and approval.
 */
return [
    // Master toggle for routing curriculum PDFs through the local Node PDF engine.
    'enabled' => (bool) env('PDF_ENGINE_ENABLED', true),

    // Path to lms_k12/pdf-engine on the queue worker host.
    'dir' => env('PDF_ENGINE_DIR', dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'pdf-engine'),

    // Node.js executable (>=20.16.0). Empty or "node" triggers auto-resolution across PATH and standard OS locations.
    'node' => env('PDF_ENGINE_NODE', 'node'),

    // Isolated local workspace root passed as --allowed-root. Never shared with public web roots.
    'work_dir' => env('PDF_ENGINE_WORK_DIR', storage_path('app/pdf-engine')),

    // Private Laravel disk for persisted JSON and Markdown extraction artifacts (defaults to IDMS private disk).
    'artifact_disk' => env('PDF_ENGINE_ARTIFACT_DISK', env('IDMS_DISK', 'digitalocean')),

    // Engine defaults (teachers never choose OCR mode or languages manually).
    'ocr_mode' => env('PDF_ENGINE_OCR_MODE', 'smart'),
    'language' => env('PDF_ENGINE_LANGUAGE', 'auto'),
    'ocr_concurrency' => max(1, min(4, (int) env('PDF_ENGINE_OCR_CONCURRENCY', 1))),

    'limits' => [
        'max_bytes' => (int) env('PDF_ENGINE_MAX_BYTES', 209715200),          // 200 MiB
        'max_pages' => (int) env('PDF_ENGINE_MAX_PAGES', 2000),
        'page_limit_mode' => env('PDF_ENGINE_PAGE_LIMIT_MODE', 'reject'),    // reject | truncate
        'page_timeout_ms' => (int) env('PDF_ENGINE_PAGE_TIMEOUT_MS', 60000), // 60s
        'doc_timeout_ms' => (int) env('PDF_ENGINE_DOC_TIMEOUT_MS', 1800000), // 30m
    ],

    // Large books are read in page ranges so a stopped worker loses at most one range, and no single queue job has to outlive a whole book.
    'batch' => [
        'enabled' => (bool) env('PDF_ENGINE_BATCH_ENABLED', true),
        // Pages per range. A PDF with this many pages or fewer is read in one run, exactly as before.
        'size' => max(1, min(100, (int) env('PDF_ENGINE_BATCH_SIZE', 10))),
        // A queue job works through ranges for about this long, then queues its own continuation (checkpoints are saved first).
        'job_budget_seconds' => max(60, (int) env('PDF_ENGINE_BATCH_JOB_BUDGET_SECONDS', 900)),
        // A range that failed this many times stops the extraction (retry resumes from the checkpoints).
        'max_attempts' => max(1, (int) env('PDF_ENGINE_BATCH_MAX_ATTEMPTS', 3)),
        // A range claimed by a worker whose heartbeat is older than this is taken over.
        'stale_claim_seconds' => max(60, (int) env('PDF_ENGINE_BATCH_STALE_CLAIM_SECONDS', 120)),
        // Finished ranges are kept this long after a successful merge (they are not needed once the merged result is stored).
        'keep_after_merge_hours' => max(0, (int) env('PDF_ENGINE_BATCH_KEEP_HOURS', 0)),
    ],

    'heartbeat_ms' => (int) env('PDF_ENGINE_HEARTBEAT_MS', 10000),
    'progress_throttle_seconds' => max(1, (int) env('PDF_ENGINE_PROGRESS_THROTTLE_SECONDS', 2)),
    'partial_on_abort' => (bool) env('PDF_ENGINE_PARTIAL_ON_ABORT', false),

    // Default to 1 active PDF extraction job per worker/host to bound OCR memory (~250-360 MB RSS per job).
    'max_concurrent_jobs' => max(1, (int) env('PDF_ENGINE_MAX_CONCURRENT_JOBS', 1)),
    'slot_wait_seconds' => max(0, (int) env('PDF_ENGINE_SLOT_WAIT_SECONDS', 300)),

    // Queue coordination: job_timeout_seconds must cover slot_wait_seconds + doc_timeout_ms / 1000 + staging/cleanup overhead,
    // and queue retry_after must strictly exceed job_timeout_seconds.
    'job_timeout_seconds' => max(
        300,
        (int) env(
            'PDF_ENGINE_JOB_TIMEOUT_SECONDS',
            ((int) max(0, (int) env('PDF_ENGINE_SLOT_WAIT_SECONDS', 300)))
                + ((int) ceil(((int) env('PDF_ENGINE_DOC_TIMEOUT_MS', 1800000)) / 1000))
                + 180
        )
    ),
    // Curriculum extraction always uses its own queue connection (config/queue.php `pdf_extraction`) so a generic
    // worker never picks these jobs up and the dedicated worker never picks up anything else.
    'queue_connection' => env('PDF_ENGINE_QUEUE_CONNECTION', 'pdf_extraction'),
    'queue' => env('PDF_ENGINE_QUEUE', 'pdf-extraction'),

    'supported_schema_name' => 'scholar.pdf-extraction',
    'supported_schema_version' => '1.2.0',

    // Minimum age before unheld staging/work attempt folders are considered orphaned and swept.
    'orphan_ttl_seconds' => max(300, (int) env('PDF_ENGINE_ORPHAN_TTL_SECONDS', 7200)),
];
