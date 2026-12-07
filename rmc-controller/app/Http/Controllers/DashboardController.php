<?php

namespace App\Http\Controllers;

use App\Models\A3ReportLine;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\MaterialMonthClosing;
use App\Models\PlanningState;
use App\Models\SalesOrderRow;
use App\Models\Warehouse;
use App\Services\BomConversionService;
use App\Services\ImportCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, BomConversionService $conversion)
    {
        if (! $request->user()->can('dashboard.view')) {
            abort_unless($request->user()->can('a3.view'), 403);

            return redirect()->route('a3-report.index');
        }

        $planning = PlanningState::current();
        $periods = $planning->periods()->orderBy('month')->get();
        $bom = BomMaster::currentMaster()->get();
        $counts = [
            'materials' => $bom->pluck('part_no_erp')->unique()->count(),
            'fgs' => $bom->pluck('part_no_fg_erp')->unique()->count(),
            'local' => $bom->where('source', 'LOCAL')->pluck('part_no_erp')->unique()->count(),
            'import' => $bom->where('source', 'IMPORT')->pluck('part_no_erp')->unique()->count(),
        ];
        $batches = ImportBatch::with('user')->whereIn('type', ['SO', 'BOM'])
            ->when(! $request->user()->can('admin'), fn ($query) => $query->where('user_id', $request->user()->id))
            ->latest()->orderByDesc('id')->limit(6)->get();
        $coverage = $conversion->coverage($planning, $periods->pluck('id')->all());
        $issueCount = $coverage['unmatched']->count() + count($coverage['missing_period_ids']);
        $soRowCount = SalesOrderRow::whereHas('batch', fn ($query) => $query->where('type', 'SO')->whereNotNull('committed_at'))
            ->whereHas('quantities', fn ($query) => $query->current())->count();

        $currentMonth = CarbonImmutable::now(config('app.timezone'))->startOfMonth();
        $currentPeriod = $periods->first(fn ($period) => $period->month->format('Y-m') === $currentMonth->format('Y-m'));
        $calculations = app(ImportCalculationService::class);
        $materialKeys = $bom->map(fn ($item) => $calculations->key($item->part_no_erp, $item->unit, $item->source))
            ->unique()->values();
        $currentLines = A3ReportLine::whereIn('material_key', $materialKeys)
            ->whereHas('report', fn ($query) => $query->whereDate('month', $currentMonth->format('Y-m-d')))
            ->with('warehouseStocks')->get()->keyBy('material_key');
        $activeWarehouseIds = Warehouse::where('is_active', true)->pluck('id');
        $readiness = [
            'missing_reports' => $materialKeys->diff($currentLines->keys())->count(),
            'incomplete_beginning' => 0,
            'missing_minimum' => $currentLines->whereNull('minimum_stock')->count(),
        ];
        foreach ($currentLines as $line) {
            $stocks = $line->warehouseStocks->keyBy('warehouse_id');
            // Existing balances at inactive warehouses still form part of the global stock.
            $warehouseIds = $activeWarehouseIds->merge($stocks->keys())->unique();
            if ($warehouseIds->isEmpty() || $warehouseIds->contains(
                fn ($id) => $stocks->get($id)?->beginning_stock === null,
            )) {
                $readiness['incomplete_beginning']++;
            }
        }

        $latestSoBatch = ImportBatch::where('type', 'SO')->whereNotNull('committed_at')
            ->orderByDesc('committed_at')->orderByDesc('id')->first();
        $latestSoEdit = AuditLog::whereIn('action', ['so.create', 'so.revise', 'so.delete'])->latest('id')->first();
        $lastSoUpdate = collect([$latestSoBatch?->committed_at, $latestSoEdit?->created_at])
            ->filter()->sortDesc()->first();

        $closings = collect(['IMPORT', 'LOCAL'])->mapWithKeys(fn ($source) => [$source => [
            'closed' => MaterialMonthClosing::closed()->where('source', $source)->orderByDesc('month')->orderByDesc('id')->first(),
            'latest' => MaterialMonthClosing::where('source', $source)->orderByDesc('updated_at')->orderByDesc('id')->first(),
        ]]);
        $activityLabels = [
            'so.create' => 'SO ditambahkan',
            'so.revise' => 'SO diperbarui',
            'so.delete' => 'SO dihapus',
            'bom.create' => 'BOM ditambahkan',
            'bom.revise' => 'BOM diperbarui',
            'bom.deactivate' => 'BOM dinonaktifkan',
            'bom.delete' => 'BOM dihapus',
            'calculation.month.close' => 'Bulan ditutup',
            'calculation.month.reopen' => 'Penutupan bulan dibuka kembali',
            'a3.daily.actual_receipt' => 'Penerimaan aktual A3 diperbarui',
            'a3.daily.actual_out' => 'Pengeluaran aktual A3 diperbarui',
            'a3.daily.schedule_receipt' => 'Jadwal penerimaan A3 diperbarui',
            'a3.warehouse.transfer' => 'Transfer gudang dicatat',
            'a3.material.settings' => 'Pengaturan material A3 diperbarui',
        ];
        $activities = $request->user()->can('audit.view')
            ? AuditLog::with('user')->whereIn('action', array_keys($activityLabels))->latest('id')->limit(6)->get()
            : collect();

        return view('dashboard.index', compact(
            'counts', 'planning', 'batches', 'issueCount', 'periods', 'soRowCount', 'coverage',
            'currentMonth', 'currentPeriod', 'materialKeys', 'readiness', 'lastSoUpdate',
            'closings', 'activities', 'activityLabels',
        ));
    }
}
