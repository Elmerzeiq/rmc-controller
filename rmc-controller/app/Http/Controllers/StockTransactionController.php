<?php

namespace App\Http\Controllers;

use App\Http\Requests\StockTransactionRequest;
use App\Models\PlanningState;
use App\Models\StockAccount;
use App\Models\StockMovement;
use App\Services\ReportExportService;
use App\Services\StockLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockTransactionController extends Controller
{
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'to' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'account' => 'nullable|integer|exists:stock_accounts,id',
            'q' => 'nullable|string|max:255', 'page' => 'nullable|integer|min:1', 'export' => 'nullable|boolean',
        ]);
        $from = $data['from'] ?? $data['to'] ?? now()->format('Y-m-d');
        $to = $data['to'] ?? $from;
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 365) {
            throw ValidationException::withMessages(['to' => 'Rentang tanggal harus berurutan, maksimal 366 hari.']);
        }

        return [$from, $to];
    }

    private function paginate($items, Request $request, array $query): LengthAwarePaginator
    {
        $page = $request->integer('page', 1);

        return new LengthAwarePaginator($items->forPage($page, 20)->values(), $items->count(), 20, $page,
            ['path' => $request->url(), 'query' => $query]);
    }

    public function index(Request $request, StockLedgerService $service, ReportExportService $exports)
    {
        [$from, $to] = $this->range($request);
        $accounts = $service->accounts();
        $all = $service->dailyRows($from, $to, $request->filled('account') ? $request->integer('account') : null, $request->input('q'));
        $query = array_filter(['from' => $from, 'to' => $to, 'account' => $request->input('account'), 'q' => $request->input('q')], fn ($v) => $v !== null && $v !== '');
        if ($request->boolean('export')) {
            return $exports->download('stok-harian-'.$from.'-'.$to,
                ['TANGGAL', 'PART NO ERP', 'PART NAME', 'UNIT', 'SALDO AWAL', 'MASUK', 'KELUAR', 'PENYESUAIAN', 'SALDO AKHIR'],
                $all->map(fn ($row) => [$row['date'], $row['account']->part_no_erp, $row['account']->part_name, $row['account']->unit,
                    $row['opening'], $row['in'], $row['out'], $row['adjustment'], $row['closing']]), range(4, 8));
        }
        $rows = $this->paginate($all, $request, $query);

        return view('stock-transactions.index', compact('rows', 'accounts', 'from', 'to', 'query'));
    }

    public function show(Request $request, StockAccount $stockAccount, StockLedgerService $service, ReportExportService $exports)
    {
        [$from, $to] = $this->range($request);
        $query = ['from' => $from, 'to' => $to];
        $all = $service->ledger($stockAccount, $from, $to);
        $daily = $service->dailyRows($from, $to, $stockAccount->id);
        if ($request->boolean('export')) {
            return $exports->download('kartu-stok-'.$stockAccount->part_no_erp,
                ['TANGGAL', 'PART NO ERP', 'UNIT', 'JENIS', 'REFERENSI', 'KETERANGAN', 'JUMLAH', 'SALDO SEBELUM', 'SALDO SESUDAH'],
                $all->map(fn ($row) => [$row['date'], $stockAccount->part_no_erp, $stockAccount->unit, $row['type'],
                    $row['reference'], $row['notes'], $row['quantity'], $row['before'], $row['after']]), [6, 7, 8]);
        }
        $rows = $this->paginate($all, $request, $query);

        return view('stock-transactions.show', compact('stockAccount', 'rows', 'daily', 'from', 'to', 'query'));
    }

    public function openingCreate(StockLedgerService $service)
    {
        $planning = PlanningState::current();
        $materials = $service->materialChoices()->except(StockAccount::pluck('material_key')->all());

        return view('stock-transactions.opening-create', compact('materials', 'planning'));
    }

    public function openingStore(StockTransactionRequest $request, StockLedgerService $service)
    {
        $account = $service->saveOpening($request->validated());

        return redirect()->route('stock-transactions.show', [$account, 'from' => $account->opening_date->format('Y-m-d'), 'to' => $account->opening_date->format('Y-m-d')])
            ->with('success', 'Saldo awal material tersimpan. Transaksi harian sudah dapat dicatat.');
    }

    public function openingEdit(StockAccount $stockAccount)
    {
        return view('stock-transactions.opening-edit', compact('stockAccount'));
    }

    public function openingUpdate(StockTransactionRequest $request, StockAccount $stockAccount, StockLedgerService $service)
    {
        $account = $service->saveOpening($request->validated(), $stockAccount);

        return redirect()->route('stock-transactions.show', [$account, 'from' => $account->opening_date->format('Y-m-d'), 'to' => $account->opening_date->format('Y-m-d')])
            ->with('success', 'Saldo awal diperbarui. Saldo harian dan Calculation Import mengikuti data terbaru.');
    }

    public function create(Request $request, StockLedgerService $service)
    {
        $request->validate(['account' => 'nullable|integer|exists:stock_accounts,id', 'date' => 'nullable|date_format:Y-m-d|before_or_equal:today']);
        $accounts = $service->accounts();
        $account = $request->filled('account') ? $accounts->firstWhere('id', $request->integer('account')) : $accounts->first();
        $date = $request->input('date', now()->format('Y-m-d'));
        $balance = $account ? $service->dailyRows(now()->format('Y-m-d'), now()->format('Y-m-d'), $account->id)->first()['closing'] ?? null : null;
        $entryKey = (string) Str::uuid();

        return view('stock-transactions.create', compact('accounts', 'account', 'date', 'balance', 'entryKey'));
    }

    public function store(StockTransactionRequest $request, StockLedgerService $service)
    {
        $movement = $service->createMovement($request->validated());

        return redirect()->route('stock-transactions.show', [$movement->stock_account_id,
            'from' => $movement->transaction_date->format('Y-m-d'), 'to' => $movement->transaction_date->format('Y-m-d')])
            ->with('success', 'Transaksi stok tersimpan.');
    }

    public function edit(StockMovement $stockMovement)
    {
        $account = $stockMovement->account;
        $stockMovement->refresh();

        return view('stock-transactions.edit', compact('stockMovement', 'account'));
    }

    public function update(StockTransactionRequest $request, StockMovement $stockMovement, StockLedgerService $service)
    {
        $movement = $service->updateMovement($stockMovement, $request->validated());

        return redirect()->route('stock-transactions.show', [$movement->stock_account_id,
            'from' => $movement->transaction_date->format('Y-m-d'), 'to' => $movement->transaction_date->format('Y-m-d')])
            ->with('success', 'Transaksi stok diperbarui.');
    }

    public function destroy(Request $request, StockMovement $stockMovement, StockLedgerService $service)
    {
        $data = $request->validate(['revision' => 'required|integer|min:0', 'confirmed' => 'required|accepted']);
        $accountId = $stockMovement->stock_account_id;
        $date = $stockMovement->transaction_date->format('Y-m-d');
        $service->deleteMovement($stockMovement, (int) $data['revision']);

        return redirect()->route('stock-transactions.show', [$accountId, 'from' => $date, 'to' => $date])
            ->with('success', 'Transaksi dihapus. Koreksi tercatat pada audit.');
    }
}
