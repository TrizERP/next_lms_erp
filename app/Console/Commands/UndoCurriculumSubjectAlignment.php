<?php

namespace App\Console\Commands;

use App\Models\Documents\DocumentMaster;
use App\Services\Documents\Curriculum\CurriculumStoreException;
use App\Services\Documents\Curriculum\CurriculumStructureService;
use App\Services\Documents\DocumentStorageService;
use Illuminate\Console\Command;

/** Puts the rows moved by an approved "align subject" back on their old subject, from the saved journal. */
class UndoCurriculumSubjectAlignment extends Command
{
    protected $signature = 'documents:curriculum-undo-align {document : Document id of the approved curriculum PDF}';

    protected $description = 'Undo the subject alignment made when a curriculum was approved with the align subject option';

    public function handle(CurriculumStructureService $service, DocumentStorageService $storage): int
    {
        $document = DocumentMaster::find((int) $this->argument('document'));
        if (!$document) {
            $this->error('No such document.');

            return self::FAILURE;
        }
        try {
            $restored = $service->undoAlignment($document, $storage, null);
        } catch (CurriculumStoreException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($restored as $table => $n) {
            $this->line(sprintf('%-40s %d row(s) restored', $table, $n));
        }
        $this->info('Subject alignment undone.');

        return self::SUCCESS;
    }
}
