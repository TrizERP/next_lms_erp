# PDF extraction worker (curriculum documents)

Curriculum PDFs uploaded to the Document Library are read in the background by the offline engine in `lms_k12/pdf-engine`.
Their jobs use their own queue connection and queue, so the worker for them never touches other jobs and no other worker touches them.

| Setting | Value | Where |
|---|---|---|
| Queue connection | `pdf_extraction` (database driver, table `jobs`) | `config/queue.php`; chosen by `PDF_ENGINE_QUEUE_CONNECTION`, default `pdf_extraction` |
| Queue name | `pdf-extraction` | `PDF_ENGINE_QUEUE` |
| Job timeout | `PDF_ENGINE_JOB_TIMEOUT_SECONDS`, default 2280 (slot wait 300 + engine limit 1800 + 180) | `config/pdf_engine.php` |
| Retry after | job timeout + 300 = 2580 | `config/queue.php` (`PDF_ENGINE_QUEUE_RETRY_AFTER`) |

`--timeout` of the worker must equal the job timeout and be smaller than `retry_after`; otherwise a job still running is handed to a second worker.

## Run it

Windows (development), from `next_lms_erp`:

    php artisan queue:work pdf_extraction --queue=pdf-extraction --sleep=3 --tries=3 --timeout=2280 --max-time=3600

Linux (production), supervisor:

    [program:pdf-extraction-worker]
    command=php /var/www/next_lms_erp/artisan queue:work pdf_extraction --queue=pdf-extraction --sleep=3 --tries=3 --timeout=2280 --max-time=3600
    autostart=true
    autorestart=true
    numprocesses=1
    stopwaitsecs=2400
    user=www-data

One process is the default on purpose (`PDF_ENGINE_MAX_CONCURRENT_JOBS=1`, about 300 MB per OCR job). Node 20.16 or newer must be on the worker's PATH, or set `PDF_ENGINE_NODE`.
Do not start `queue:work` on the `default` queue for this: that queue holds unrelated jobs.

## Database

`document_pdf_extractions` (migration `2026_12_11_000001_create_document_pdf_extractions_table`) must exist, or the Curriculum tab shows no progress or chapter counts.
