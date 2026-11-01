<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;

class SoImportController extends ImportController
{
    protected string $type = 'SO';

    private const EXAMPLE_PATH = 'examples/so.xlsx';

    public function index()
    {
        return parent::index()->with('hasSoExample', Storage::disk('local')->exists(self::EXAMPLE_PATH));
    }

    public function example()
    {
        abort_unless(Storage::disk('local')->exists(self::EXAMPLE_PATH), 404);

        return Storage::disk('local')->download(self::EXAMPLE_PATH, 'contoh-SO.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
