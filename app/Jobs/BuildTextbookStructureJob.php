<?php

namespace App\Jobs;

use App\Models\Documents\DocumentMaster;
use App\Models\Documents\DocumentPdfExtraction;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Textbook\TextbookStructureService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Re-reads the topics and concepts of a textbook from its stored engine result, without extracting the PDF again.
 * Used to retry a failed structure build; it never runs over a proposal that is waiting for review or already stored.
 */
class BuildTextbookStructureJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 1920;

    public function __construct(public int $documentId)
    {
        $this->timeout = max(300, (int) config('pdf_engine.job_timeout_seconds', 1920));
        $conn = config('pdf_engine.queue_connection');
        if (is_string($conn) && trim($conn) !== '') {
            $this->onConnection(trim($conn))->onQueue((string) config('pdf_engine.queue', 'pdf-extraction'));
        }
    }

    public function handle(DocumentStorageService $storage, TextbookStructureService $service): void
    {
        $document = DocumentMaster::find($this->documentId);
        $rec = $document ? DocumentPdfExtraction::where('document_id', $document->id)->where('pipeline', 'textbook')->orderByDesc('id')->first() : null;
        // The controller moves a failed build to 'structuring' before dispatching, so both states are valid here.
        if (!$document || !$rec || !in_array($rec->textbook_status, ['structure_failed', 'structuring'], true) || !$rec->json_storage_path) {
            return;
        }
        $raw = $storage->get($rec->json_storage_path);
        if ($rec->json_sha256 && !hash_equals($rec->json_sha256, hash('sha256', $raw))) {
            $rec->forceFill(['textbook_summary' => ['error' => 'The stored extraction no longer matches its checksum; extract the textbook again.']])->save();

            return;
        }
        $engine = json_decode($raw, true);
        if (!is_array($engine)) {
            return;
        }
        $service->buildAndStore($document, $rec, $engine, $storage);
    }

    public function failed(Throwable $e): void
    {
        report($e);
    }
}
