<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportCalculationState;
use App\Models\PlanningState;
use App\Models\StockAccount;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockLedgerService
{
    public function __construct(private AuditLogService $audit) {}

    public static function key(string $erp, ?string $unit): string
    {
        return hash('sha256', json_encode([$erp, $unit], JSON_THROW_ON_ERROR));
    }

    public function materialChoices(): Collection
    {
        return BomMaster::currentMaster()->source('IMPORT')->orderBy('part_no_erp')->get(['part_no_erp', 'part_name', 'unit'])
            ->groupBy(fn ($bom) => self::key($bom->part_no_erp, $bom->unit))
            ->map(fn ($items, $key) => ['material_key' => $key, 'part_no_erp' => $items->first()->part_no_erp,
                'unit' => $items->first()->unit, 'part_name' => $items->pluck('part_name')->filter()->uniqueStrict()->implode(' / ') ?: null]);
    }

    public function delta(StockMovement $movement): string
    {
        return in_array($movement->type, ['IN', 'ADJUST_IN'], true) ? $movement->quantity : bcsub('0', $movement->quantity, 6);
    }

    private function assertRevision(StockAccount $account, int $revision): void
    {
        if ($account->revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'Transaksi material ini berubah. Muat ulang halaman sebelum menyimpan.']);
        }
    }

    private function assertChronology(StockAccount $account): void
    {
        $balance = $account->opening_stock;
        foreach ($account->movements()->orderBy('transaction_date')->orderBy('id')->get() as $movement) {
            if ($movement->transaction_date->lt($account->opening_date)) {
                throw ValidationException::withMessages(['opening_date' => 'Tanggal saldo awal tidak boleh sesudah transaksi yang sudah tercatat.']);
            }
            $balance = bcadd($balance, $this->delta($movement), 6);
            if (bccomp($balance, '0', 6) < 0) {
                throw ValidationException::withMessages(['quantity' => 'Saldo menjadi negatif pada '.$movement->transaction_date->format('d-m-Y').'. Periksa jumlah dan urutan transaksi.']);
            }
        }
    }

    private function invalidate(): void
    {
        ImportCalculationState::query()->increment('revision');
    }

    public function saveOpening(array $data, ?StockAccount $existing = null): StockAccount
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data, $existing) {
            if ($existing) {
                $account = StockAccount::lockForUpdate()->findOrFail($existing->id);
                $this->assertRevision($account, (int) $data['revision']);
            } else {
                $planning = PlanningState::lockForUpdate()->findOrFail(1);
                if ($planning->revision !== (int) $data['planning_revision']) {
                    throw ValidationException::withMessages(['material_key' => 'BOM berubah sejak halaman dibuka. Pilih kembali material.']);
                }
                $material = $this->materialChoices()->get($data['material_key']);
                if (! $material) {
                    throw ValidationException::withMessages(['material_key' => 'Pilih material IMPORT dari BOM Master aktif.']);
                }
                if (StockAccount::where('material_key', $data['material_key'])->exists()) {
                    throw ValidationException::withMessages(['material_key' => 'Saldo awal material dan UNIT ini sudah ada. Gunakan ubah saldo awal pada kartu stok.']);
                }
                $account = new StockAccount([...$material, 'created_by' => auth()->id()]);
            }
            $before = $account->exists ? $account->toArray() : null;
            $account->fill([
                'opening_date' => $data['opening_date'], 'opening_stock' => $data['opening_stock'],
                'opening_reference' => $data['opening_reference'] ?? null, 'opening_notes' => $data['opening_notes'] ?? null,
            ])->save();
            $this->assertChronology($account);
            $account->increment('revision');
            $this->invalidate();
            $this->audit->record($existing ? 'stock.opening.update' : 'stock.opening.create', $account, $before, $account->fresh()->toArray());

            return $account->fresh();
        }, 3));
    }

    private function movementValues(array $data): array
    {
        return [
            'transaction_date' => $data['transaction_date'], 'type' => $data['type'],
            'quantity' => bcadd($data['quantity'], '0', 6),
            'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
        ];
    }

    private function assertDate(StockAccount $account, string $date): void
    {
        if (CarbonImmutable::parse($date)->lt($account->opening_date)) {
            throw ValidationException::withMessages(['transaction_date' => 'Tanggal transaksi tidak boleh sebelum tanggal saldo awal.']);
        }
    }

    public function createMovement(array $data): StockMovement
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $account = StockAccount::lockForUpdate()->findOrFail($data['stock_account_id']);
            $values = $this->movementValues($data);
            $duplicate = StockMovement::where('entry_key', $data['entry_key'])->first();
            if ($duplicate) {
                $same = $duplicate->stock_account_id === $account->id;
                foreach ($values as $field => $value) {
                    $stored = $field === 'transaction_date' ? $duplicate->transaction_date->format('Y-m-d') : $duplicate->$field;
                    $same = $same && $stored === $value;
                }
                if (! $same) {
                    throw ValidationException::withMessages(['entry_key' => 'Form sudah dipakai untuk transaksi lain. Buka form baru.']);
                }

                return $duplicate;
            }
            $this->assertRevision($account, (int) $data['revision']);
            $this->assertDate($account, $values['transaction_date']);
            $movement = $account->movements()->create([...$values, 'entry_key' => $data['entry_key'], 'created_by' => auth()->id()]);
            $this->assertChronology($account);
            $account->increment('revision');
            $this->invalidate();
            $this->audit->record('stock.movement.create', $movement, null, $movement->toArray());

            return $movement;
        }, 3));
    }

    public function updateMovement(StockMovement $movement, array $data): StockMovement
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($movement, $data) {
            $account = StockAccount::lockForUpdate()->findOrFail($movement->stock_account_id);
            $this->assertRevision($account, (int) $data['revision']);
            $movement = StockMovement::lockForUpdate()->findOrFail($movement->id);
            $this->assertDate($account, $data['transaction_date']);
            $before = $movement->toArray();
            $movement->update($this->movementValues($data));
            $this->assertChronology($account);
            $account->increment('revision');
            $this->invalidate();
            $this->audit->record('stock.movement.update', $movement, $before, $movement->fresh()->toArray());

            return $movement->fresh();
        }, 3));
    }

    public function deleteMovement(StockMovement $movement, int $revision): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($movement, $revision) {
            $account = StockAccount::lockForUpdate()->findOrFail($movement->stock_account_id);
            $this->assertRevision($account, $revision);
            $movement = StockMovement::lockForUpdate()->findOrFail($movement->id);
            $before = $movement->toArray();
            $movement->delete();
            $this->assertChronology($account);
            $account->increment('revision');
            $this->invalidate();
            $this->audit->record('stock.movement.delete', $movement, $before, null);
        }, 3));
    }

    public function accounts(?string $search = null, ?int $id = null): Collection
    {
        $query = StockAccount::query()->when($id !== null, fn ($q) => $q->whereKey($id));
        if ($search !== null && $search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(fn ($q) => $q->whereRaw("part_no_erp LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("part_name LIKE ? ESCAPE '!'", [$pattern]));
        }

        return $query->orderBy('part_no_erp')->orderBy('unit')->get();
    }

    public function dailyRows(string $from, string $to, ?int $accountId = null, ?string $search = null): Collection
    {
        $accounts = $this->accounts($search, $accountId)->filter(fn ($a) => $a->opening_date->format('Y-m-d') <= $to);
        $movements = StockMovement::whereIn('stock_account_id', $accounts->pluck('id'))->where('transaction_date', '<=', $to)
            ->orderBy('transaction_date')->orderBy('id')->get()->groupBy('stock_account_id');
        $result = [];
        foreach ($accounts as $account) {
            $balance = $account->opening_stock;
            $entries = $movements->get($account->id, collect());
            foreach ($entries->filter(fn ($entry) => $entry->transaction_date->format('Y-m-d') < $from) as $entry) {
                $balance = bcadd($balance, $this->delta($entry), 6);
            }
            $byDate = $entries->groupBy(fn ($entry) => $entry->transaction_date->format('Y-m-d'));
            $start = max($from, $account->opening_date->format('Y-m-d'));
            for ($day = CarbonImmutable::parse($start); $day->format('Y-m-d') <= $to; $day = $day->addDay()) {
                $date = $day->format('Y-m-d');
                $row = ['date' => $date, 'account' => $account, 'opening' => $balance, 'in' => '0.000000', 'out' => '0.000000', 'adjustment' => '0.000000'];
                foreach ($byDate->get($date, collect()) as $entry) {
                    $field = match ($entry->type) {
                        'IN' => 'in', 'OUT' => 'out', default => 'adjustment'
                    };
                    $row[$field] = bcadd($row[$field], $field === 'adjustment' ? $this->delta($entry) : $entry->quantity, 6);
                    $balance = bcadd($balance, $this->delta($entry), 6);
                }
                $row['closing'] = $balance;
                $result[] = $row;
            }
        }

        return collect($result)->sort(fn ($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['account']->part_no_erp, $b['account']->part_no_erp) ?: strcmp($a['account']->unit ?? '', $b['account']->unit ?? ''))->values();
    }

    public function ledger(StockAccount $account, string $from, string $to): Collection
    {
        $rows = [];
        $balance = $account->opening_stock;
        $openingDate = $account->opening_date->format('Y-m-d');
        if ($openingDate >= $from && $openingDate <= $to) {
            $rows[] = ['date' => $openingDate, 'type' => 'Saldo awal', 'quantity' => $balance, 'before' => null, 'after' => $balance,
                'reference' => $account->opening_reference, 'notes' => $account->opening_notes, 'movement' => null];
        }
        foreach ($account->movements()->with('user')->where('transaction_date', '<=', $to)->orderBy('transaction_date')->orderBy('id')->get() as $entry) {
            $before = $balance;
            $balance = bcadd($balance, $this->delta($entry), 6);
            if ($entry->transaction_date->format('Y-m-d') >= $from) {
                $rows[] = ['date' => $entry->transaction_date->format('Y-m-d'), 'type' => StockMovement::TYPES[$entry->type],
                    'quantity' => $entry->quantity, 'before' => $before, 'after' => $balance,
                    'reference' => $entry->reference, 'notes' => $entry->notes, 'movement' => $entry];
            }
        }

        return collect($rows);
    }

    public function monthlyOpenings(array $materialKeys, string $throughMonth): array
    {
        $latest = min($throughMonth, CarbonImmutable::today(config('app.timezone'))->startOfMonth()->format('Y-m-d'));
        $accounts = StockAccount::whereIn('material_key', $materialKeys)->where('opening_date', '<=', $latest)->get();
        $movements = StockMovement::whereIn('stock_account_id', $accounts->pluck('id'))->where('transaction_date', '<', $latest)
            ->orderBy('transaction_date')->orderBy('id')->get()->groupBy('stock_account_id');
        $result = [];
        foreach ($accounts as $account) {
            $boundary = CarbonImmutable::parse($account->opening_date->format('Y-m-d'));
            if ($boundary->day !== 1) {
                $boundary = $boundary->startOfMonth()->addMonth();
            }
            $balance = $account->opening_stock;
            $entries = $movements->get($account->id, collect())->values();
            $index = 0;
            for (; $boundary->format('Y-m-d') <= $latest; $boundary = $boundary->addMonth()) {
                $date = $boundary->format('Y-m-d');
                while ($index < $entries->count() && $entries[$index]->transaction_date->format('Y-m-d') < $date) {
                    $balance = bcadd($balance, $this->delta($entries[$index]), 6);
                    $index++;
                }
                $result[$account->material_key][$date] = $balance;
            }
        }

        return $result;
    }
}
