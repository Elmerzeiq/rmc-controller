<?php

namespace App\Http\Controllers;

use App\Services\ImportCalculationService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class ImportCalculationController extends Controller
{
    public function index(Request $request, ImportCalculationService $service, ReportExportService $exports)
    {
        $data = $request->validate([
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $columns = ImportCalculationService::COLUMNS;
        $all = $service->rows($data['q'] ?? null);
        if ($request->boolean('export')) {
            return $exports->download(
                'calculation-import',
                array_keys($columns),
                $all->map(fn ($bom) => array_map(fn ($field) => $bom->$field, array_values($columns))),
                [7, 9],
                [7 => '#,##0', 9 => '#,##0.00####'],
            );
        }

        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator(
            $all->forPage($page, 20)->values(), $all->count(), 20, $page,
            ['path' => $request->url(), 'query' => $request->except('page', 'export')],
        );

        return view('calculation-import.index', compact('rows', 'columns'));
    }
}
