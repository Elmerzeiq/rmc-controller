<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportStockRequest;
use App\Models\ImportStockMovement;
use App\Models\PlanningState;
use App\Services\ImportStockService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class ImportStockController extends Controller
{
    private function paginate($items, Request $request): LengthAwarePaginator
    {
        $page = $request->integer('page', 1);

        return new LengthAwarePaginator($items->forPage($page, 20)->values(), $items->count(), 20, $page,
            ['path' => $request->url(), 'query' => $request->except('page')]);
    }

    public function index(Request $request, ImportStockService $service, ReportExportService $exports)
    {
        $request->validate(['date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'q' => 'nullable|string|max:255', 'page' => 'nullable|integer|min:1', 'export' => 'nullable|boolean']);
        $date = $request->input('date') ?? now()->format('Y-m-d');
        $all = $service->balances($date, $request->input('q'));
        if ($request->boolean('export')) {
            return $exports->download('stok-import-'.$date, ['PART NO ERP', 'PART NAME', 'UNIT', 'TANGGAL SALDO AWAL',
                'SALDO AWAL', 'TOTAL MASUK', 'TOTAL KELUAR', 'SALDO AKTUAL'],
                $all->map(fn ($row) => [$row['part_no_erp'], $row['part_name'], $row['unit'],
                    $row['account']?->opening_date->format('Y-m-d'),
                    $row['opening'], $row['incoming'], $row['outgoing'], $row['balance']]), [4, 5, 6, 7]);
        }
        $rows = $this->paginate($all, $request);

        return view('import-stock.index', compact('rows', 'date'));
    }

    public function create(Request $request, ImportStockService $service)
    {
        $materials = $service->materials();
        $revision = $service->revision();
        $planning = PlanningState::current();

        return view('import-stock.create', compact('materials', 'revision', 'planning'));
    }

    public function store(ImportStockRequest $request, ImportStockService $service)
    {
        $service->save($request->validated());

        return redirect()->route('import-stock.index')->with('success', 'Transaksi tersimpan dan saldo stok IMPORT telah diperbarui.');
    }

    public function history(Request $request, ImportStockService $service)
    {
        $request->validate(['q' => 'nullable|string|max:255', 'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])], 'type' => 'nullable|in:in,out',
            'page' => 'nullable|integer|min:1']);
        $movements = ImportStockMovement::with('account')
            ->when($request->filled('q'), fn ($query) => $query->whereHas('account',
                fn ($account) => $account->whereLike('part_no_erp', '%'.$request->input('q').'%')))
            ->when($request->filled('from'), fn ($query) => $query->where('transaction_date', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($query) => $query->where('transaction_date', '<=', $request->input('to')))
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->input('type')))
            ->orderByDesc('transaction_date')->orderByDesc('id')->paginate(20)->withQueryString();
        $revision = $service->revision();
        $planning = PlanningState::current();

        return view('import-stock.history', compact('movements', 'revision', 'planning'));
    }

    public function cancel(Request $request, int $movement, ImportStockService $service)
    {
        $data = $request->validate(['revision' => 'required|string|regex:/^[a-f0-9]{64}$/D',
            'planning_revision' => 'required|integer|min:0', 'cancellation_reason' => 'required|string|max:255']);
        $service->cancel($movement, $data);

        return redirect()->route('import-stock.history')->with('success', 'Transaksi dibatalkan. Saldo diperbarui dan riwayat tetap tersimpan.');
    }
}
