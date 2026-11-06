<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportStockAccount;
use App\Models\ImportStockMovement;
use App\Models\PlanningState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportStockService
{
    private const MAX_BALANCE = '99999999999999.999999';

    public function __construct(private AuditLogService $audit) {}

    private function key(string $erp, ?string $unit): string
    {
        return hash('sha256', json_encode([$erp, $unit], JSON_THROW_ON_ERROR));
    }

    public function revision(): string
    {
        return hash('sha256', ImportStockAccount::orderBy('id')->get(['id', 'revision'])->toJson());
    }

    public function materials(): Collection
    {
        $options = BomMaster::currentMaster()->source('IMPORT')->orderBy('part_no_erp')->get(['part_no_erp', 'unit', 'part_name'])
            ->groupBy(fn ($bom) => $this->key($bom->part_no_erp, $bom->unit))
            ->map(fn ($items, $key) => ['material_key' => $key, 'part_no_erp' => $items->first()->part_no_erp,
                'unit' => $items->first()->unit, 'part_name' => $items->pluck('part_name')->filter()->unique()->join(' / ')]);
        foreach (ImportStockAccount::orderBy('part_no_erp')->get() as $account) {
            if (! $options->has($account->material_key)) {
                $options->put($account->material_key, ['material_key' => $account->material_key,
                    'part_no_erp' => $account->part_no_erp, 'unit' => $account->unit, 'part_name' => '']);
            }
        }

        return $options->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp'])
            ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }

    public function balances(string $date, ?string $search = null): Collection
    {
        $accounts = ImportStockAccount::with(['movements' => fn ($query) => $query->whereNull('cancelled_at')
            ->where('transaction_date', '<=', $date)->orderBy('transaction_date')->orderBy('id')])->get()->keyBy('material_key');

        return $this->materials()->filter(fn ($material) => $search === null || $search === '' ||
            mb_stripos($material['part_no_erp'].' '.$material['part_name'].' '.$material['unit'], $search) !== false)
            ->map(function ($material) use ($accounts, $date) {
                $account = $accounts->get($material['material_key']);
                $known = $account && $account->opening_date->format('Y-m-d') <= $date;
                $incoming = '0.000000';
                $outgoing = '0.000000';
                foreach ($account?->movements ?? [] as $movement) {
                    if ($movement->type === 'in') {
                        $incoming = bcadd($incoming, $movement->quantity, 6);
                    } else {
                        $outgoing = bcadd($outgoing, $movement->quantity, 6);
                    }
                }

                return [...$material, 'account' => $account, 'opening' => $known ? $account->opening_quantity : null,
                    'incoming' => $known ? $incoming : null, 'outgoing' => $known ? $outgoing : null,
                    'balance' => $known ? bcsub(bcadd($account->opening_quantity, $incoming, 6), $outgoing, 6) : null];
            })->values();
    }

    public function balanceAt(string $materialKey, string $date): ?string
    {
        $account = ImportStockAccount::with(['movements' => fn ($query) => $query->whereNull('cancelled_at')
            ->where('transaction_date', '<=', $date)])->where('material_key', $materialKey)->first();
        if (! $account || $account->opening_date->format('Y-m-d') > $date) {
            return null;
        }
        $balance = $account->opening_quantity;
        foreach ($account->movements as $movement) {
            $balance = $movement->type === 'in' ? bcadd($balance, $movement->quantity, 6) : bcsub($balance, $movement->quantity, 6);
        }

        return $balance;
    }

    private function assertRevision(array $data): void
    {
        if (! hash_equals($this->revision(), $data['revision']) ||
            PlanningState::lockForUpdate()->findOrFail(1)->revision !== (int) $data['planning_revision']) {
            throw ValidationException::withMessages(['revision' => 'Data berubah sejak form dibuka. Muat ulang sebelum menyimpan.']);
        }
    }

    private function assertBalance(ImportStockAccount $account): void
    {
        $balance = $account->opening_quantity;
        foreach ($account->movements()->whereNull('cancelled_at')->orderBy('transaction_date')->orderBy('id')->get() as $movement) {
            if ($movement->transaction_date->lt($account->opening_date)) {
                throw ValidationException::withMessages(['transaction_date' => 'Tanggal transaksi tidak boleh mendahului tanggal saldo awal.']);
            }
            $balance = $movement->type === 'in' ? bcadd($balance, $movement->quantity, 6) : bcsub($balance, $movement->quantity, 6);
            if (bccomp($balance, '0', 6) < 0) {
                throw ValidationException::withMessages(['quantity' => 'Transaksi membuat saldo negatif pada '.$movement->transaction_date->format('d-m-Y').'. Periksa jumlah dan urutan transaksi.']);
            }
            if (bccomp($balance, self::MAX_BALANCE, 6) > 0) {
                throw ValidationException::withMessages(['quantity' => 'Saldo melebihi batas 14 digit dan 6 desimal.']);
            }
        }
    }

    public function save(array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $this->assertRevision($data);
            $material = $this->materials()->firstWhere('material_key', $data['material_key']);
            if (! $material) {
                throw ValidationException::withMessages(['material_key' => 'Pilih material IMPORT yang tersedia.']);
            }
            $account = ImportStockAccount::where('material_key', $data['material_key'])->lockForUpdate()->first();
            $quantity = bcadd(str_replace(',', '.', $data['quantity']), '0', 6);
            if ($data['type'] === 'opening') {
                $before = $account?->toArray();
                $account ??= new ImportStockAccount(['material_key' => $data['material_key'],
                    'part_no_erp' => $material['part_no_erp'], 'unit' => $material['unit'], 'revision' => 0,
                    'created_by' => auth()->id()]);
                $account->fill(['opening_date' => $data['transaction_date'], 'opening_quantity' => $quantity,
                    'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
                    'revision' => $account->revision + 1])->save();
                $this->assertBalance($account);
                $this->audit->record('stock.import.opening', $account, $before, $account->fresh()->toArray());

                return;
            }
            if (! $account) {
                throw ValidationException::withMessages(['material_key' => 'Isi saldo awal material ini terlebih dahulu. Isi 0 bila stok awal memang nol.']);
            }
            if (bccomp($quantity, '0', 6) <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah barang masuk/keluar harus lebih dari nol.']);
            }
            $movement = $account->movements()->create(['transaction_date' => $data['transaction_date'],
                'type' => $data['type'], 'quantity' => $quantity, 'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null, 'created_by' => auth()->id()]);
            $this->assertBalance($account);
            $account->increment('revision');
            $this->audit->record('stock.import.'.$data['type'], $movement, null, $movement->fresh()->toArray());
        }, 3));
    }

    public function cancel(int $id, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($id, $data) {
            $this->assertRevision($data);
            $movement = ImportStockMovement::lockForUpdate()->findOrFail($id);
            if ($movement->cancelled_at) {
                throw ValidationException::withMessages(['revision' => 'Transaksi ini sudah dibatalkan.']);
            }
            $before = $movement->toArray();
            $movement->update(['cancelled_at' => now(), 'cancelled_by' => auth()->id(),
                'cancellation_reason' => $data['cancellation_reason']]);
            $account = $movement->account()->lockForUpdate()->firstOrFail();
            $this->assertBalance($account);
            $account->increment('revision');
            $this->audit->record('stock.import.cancel', $movement, $before, $movement->fresh()->toArray());
        }, 3));
    }
}
