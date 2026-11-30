<?php

namespace App\Services;

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\MaterialMonthClosing;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MaterialMonthClosingService
{
    public function __construct(private ImportCalculationService $calculations, private AuditLogService $audit) {}

    public function preview(PlanningPeriod $period, string $source): array
    {
        $this->assertSource($source);
        $month = $period->month->format('Y-m-d');
        $asOf = $period->month->copy()->endOfMonth()->format('Y-m-d');
        $closing = MaterialMonthClosing::closed()->whereDate('month', $month)->where('source', $source)
            ->with('lines')->first();
        $errors = [];
        $rows = collect();
        if ($closing) {
            $rows = $closing->lines->map(fn ($line) => [
                'material' => $line->material_snapshot, 'calculation' => $line->calculation_snapshot,
                'line_id' => $line->a3_report_line_id, 'actual_stock' => $line->actual_stock,
                'variance' => $line->variance, 'error' => null,
            ]);
        } else {
            if ($asOf >= CarbonImmutable::today(config('app.timezone'))->format('Y-m-d')) {
                $errors[] = 'Bulan hanya dapat ditutup setelah seluruh tanggal bulan tersebut berakhir.';
            }
            $latest = MaterialMonthClosing::closed()->where('source', $source)->orderByDesc('month')->first();
            if ($latest && $month !== $latest->month->copy()->addMonth()->format('Y-m-d')) {
                $errors[] = 'Tutup bulan secara berurutan. Bulan berikutnya adalah '.$latest->month->copy()->addMonth()->translatedFormat('F Y').'.';
            }
            $materials = $this->calculations->materials(null, $source);
            $calculations = $this->calculations->calculateRows($materials, $period, null, $source);
            $lines = A3ReportLine::whereIn('material_key', $materials->pluck('material_key'))
                ->whereHas('report', fn ($query) => $query->whereDate('month', $month))
                ->with(['report', 'dailyValues', 'warehouseStocks', 'transfers'])->get()->keyBy('material_key');
            $rows = $calculations->map(function ($row) use ($lines, $asOf) {
                $line = $lines->get($row['material_key']);
                $stock = $line?->actualStockAt($asOf);
                $error = $stock === null ? 'Lengkapi Beginning dan transaksi A3, lalu verifikasi stok fisik.' : null;
                if ($line && $stock !== null && ! $this->hasValidDailyBalances($line)) {
                    $error = 'Saldo A3 tidak lengkap atau negatif pada salah satu tanggal. Lengkapi gudang dan koreksi transaksi.';
                }
                $material = array_intersect_key($row, array_flip([
                    'material_key', 'part_no_erp', 'unit', 'source', 'metadata', 'snp',
                ]));
                $calculation = array_diff_key($row, $material, array_flip(['months', 'input']));
                // Explicitly store the verified end-of-month balance and its original denominator.
                $calculation['actual_stock'] = $stock;
                $calculation['actual_as_of'] = $asOf;
                $calculation['actual_stock_level'] = $stock !== null && $row['next_forecast'] !== null
                    && bccomp($row['next_forecast'], '0', 6) > 0 ? bcdiv($stock, $row['next_forecast'], 6) : null;

                return ['material' => $material, 'calculation' => $calculation, 'line_id' => $line?->id,
                    'actual_stock' => $stock,
                    'variance' => $stock !== null && $row['stock_end'] !== null ? bcsub($stock, $row['stock_end'], 6) : null,
                    'error' => $error];
            });
            if ($rows->isEmpty()) {
                $errors[] = 'Belum ada material aktif untuk SOURCE ini.';
            }
            if ($rows->contains(fn ($row) => $row['error'] !== null)) {
                $errors[] = 'Masih ada material dengan saldo A3 yang belum lengkap atau belum valid.';
            }
        }

        $fingerprint = hash('sha256', json_encode([
            'month' => $month, 'source' => $source, 'rows' => $rows->values()->all(), 'errors' => $errors,
            'planning' => PlanningState::current()->revision, 'calculation' => $this->calculations->revision(),
            'a3' => A3Report::orderBy('id')->get(['id', 'revision'])->toArray(),
            'closings' => MaterialMonthClosing::orderBy('id')->get(['id', 'active_key', 'reopened_at'])->toArray(),
        ], JSON_THROW_ON_ERROR));
        $token = Crypt::encryptString(json_encode([
            'fingerprint' => $fingerprint, 'expires' => now()->addMinutes(30)->timestamp,
        ], JSON_THROW_ON_ERROR));

        return compact('rows', 'errors', 'closing', 'token', 'fingerprint', 'asOf');
    }

    private function hasValidDailyBalances(A3ReportLine $line): bool
    {
        if ($line->warehouseStocks->isEmpty()) {
            return false;
        }
        $missingWarehouseIds = Warehouse::where('is_active', true)->pluck('id')
            ->diff($line->warehouseStocks->pluck('warehouse_id'));
        if ($missingWarehouseIds->isNotEmpty()) {
            return false;
        }
        foreach ($line->warehouseStocks as $stock) {
            if ($stock->beginning_stock === null) {
                return false;
            }
            $balance = $stock->beginning_stock;
            $events = [];
            foreach ($line->dailyValues->where('warehouse_id', $stock->warehouse_id)
                ->whereIn('type', ['actual_receipt', 'actual_out']) as $value) {
                $events[$value->date->format('Y-m-d')][$value->type] = bcadd(
                    $events[$value->date->format('Y-m-d')][$value->type] ?? '0', $value->quantity, 6);
            }
            foreach ($line->transfers as $transfer) {
                $date = $transfer->date->format('Y-m-d');
                if ((int) $transfer->from_warehouse_id === (int) $stock->warehouse_id) {
                    $events[$date]['transfer_out'] = bcadd($events[$date]['transfer_out'] ?? '0', $transfer->quantity, 6);
                } elseif ((int) $transfer->to_warehouse_id === (int) $stock->warehouse_id) {
                    $events[$date]['transfer_in'] = bcadd($events[$date]['transfer_in'] ?? '0', $transfer->quantity, 6);
                }
            }
            ksort($events);
            foreach ($events as $amounts) {
                $balance = bcsub(
                    bcadd(bcadd($balance, $amounts['actual_receipt'] ?? '0', 6), $amounts['transfer_in'] ?? '0', 6),
                    bcadd($amounts['actual_out'] ?? '0', $amounts['transfer_out'] ?? '0', 6),
                    6,
                );
                if (bccomp($balance, '0', 6) < 0) {
                    return false;
                }
            }
        }

        return true;
    }

    private function assertSource(string $source): void
    {
        if (! in_array($source, ['IMPORT', 'LOCAL'], true)) {
            throw ValidationException::withMessages(['source' => 'Pilih IMPORT atau LOCAL. Penutupan dilakukan terpisah per SOURCE.']);
        }
    }

    private function assertToken(string $token, string $fingerprint): void
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $e) {
            $payload = null;
        }
        if (! is_array($payload) || ! is_string($payload['fingerprint'] ?? null)
            || ! is_int($payload['expires'] ?? null) || $payload['expires'] <= now()->timestamp
            || ! hash_equals($fingerprint, $payload['fingerprint'])) {
            throw ValidationException::withMessages(['closing' => 'Preview kedaluwarsa atau data berubah. Muat ulang dan periksa preview terbaru.']);
        }
    }

    public function close(PlanningPeriod $period, string $source, string $token, string $reason): MaterialMonthClosing
    {
        $this->assertSource($source);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Isi catatan hasil rekonsiliasi stok.']);
        }

        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($period, $source, $token, $reason) {
            PlanningState::lockForUpdate()->findOrFail(1);
            // A3 read refreshes also lock report rows; hold these until the snapshot commits.
            A3Report::orderBy('id')->lockForUpdate()->get(['id']);
            $preview = $this->preview($period, $source);
            if ($preview['closing'] || $preview['errors']) {
                throw ValidationException::withMessages(['closing' => $preview['errors'] ?: ['Bulan ini sudah ditutup.']]);
            }
            $this->assertToken($token, $preview['fingerprint']);
            $closing = MaterialMonthClosing::create([
                'month' => $period->month->format('Y-m-d'), 'source' => $source,
                'active_key' => $source.'|'.$period->month->format('Y-m-d'),
                'reason' => trim($reason), 'closed_by' => auth()->id(), 'closed_at' => now(),
            ]);
            foreach ($preview['rows'] as $row) {
                $closing->lines()->create([
                    'a3_report_line_id' => $row['line_id'], 'material_key' => $row['material']['material_key'],
                    'part_no_erp' => $row['material']['part_no_erp'], 'unit' => $row['material']['unit'],
                    'actual_stock' => $row['actual_stock'], 'variance' => $row['variance'],
                    'material_snapshot' => $row['material'], 'calculation_snapshot' => $row['calculation'],
                ]);
            }
            $this->calculations->refreshPlans($this->calculations->materials(null, $source),
                $period->month->copy()->addMonth()->format('Y-m-d'));
            app(PlanningLockService::class)->invalidateAll();
            $this->audit->record('calculation.month.close', $closing, null, [
                ...$closing->toArray(), 'material_count' => $preview['rows']->count(),
            ]);

            return $closing;
        }, 3));
    }

    public function reopen(PlanningPeriod $period, string $source, string $token, string $reason): MaterialMonthClosing
    {
        $this->assertSource($source);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Isi alasan membuka kembali bulan.']);
        }

        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($period, $source, $token, $reason) {
            PlanningState::lockForUpdate()->findOrFail(1);
            A3Report::orderBy('id')->lockForUpdate()->get(['id']);
            $preview = $this->preview($period, $source);
            $closing = $preview['closing'];
            if (! $closing) {
                throw ValidationException::withMessages(['closing' => 'Bulan ini belum ditutup atau sudah dibuka kembali.']);
            }
            $this->assertToken($token, $preview['fingerprint']);
            if (MaterialMonthClosing::closed()->where('source', $source)->where('month', '>', $closing->month)->exists()) {
                throw ValidationException::withMessages(['closing' => 'Buka kembali bulan terbaru untuk SOURCE ini terlebih dahulu.']);
            }
            $before = $closing->toArray();
            $closing->update(['active_key' => null, 'reopened_by' => auth()->id(), 'reopened_at' => now(),
                'reopen_reason' => trim($reason)]);
            $this->calculations->refreshPlans($this->calculations->materials(null, $source),
                $period->month->copy()->addMonth()->format('Y-m-d'));
            app(PlanningLockService::class)->invalidateAll();
            $this->audit->record('calculation.month.reopen', $closing, $before, $closing->fresh()->toArray());

            return $closing;
        }, 3));
    }
}
