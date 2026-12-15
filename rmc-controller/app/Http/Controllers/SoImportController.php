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

    public function sheets(\App\Http\Requests\ImportPreviewRequest $request, \App\Services\WorkbookService $workbook,
        \App\Services\PlanningPeriodService $periods)
    {
        $data = $request->validated();
        $months = $periods->range($data['base_month'], $data['end_month']);
        try {
            return response()->json($workbook->inspectSoSheets($request->file('file')->getRealPath(), $months));
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Workbook tidak dapat dibaca. Pastikan format Excel valid dan tidak diproteksi.',
            ]);
        }
    }

    public function example()
    {
        abort_unless(Storage::disk('local')->exists(self::EXAMPLE_PATH), 404);

        return Storage::disk('local')->download(self::EXAMPLE_PATH, 'contoh-SO.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
