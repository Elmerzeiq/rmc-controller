<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Services\QueuedDomainImportService;

class DomainImportController extends Controller
{
    public function reprocess(string $kind, ImportBatch $batch, QueuedDomainImportService $imports)
    {
        return $imports->result($kind, $imports->reprocess($kind, $batch));
    }
}
