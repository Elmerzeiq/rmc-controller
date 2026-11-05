<?php

namespace App\Services;

use App\Models\PlanningPeriod;
use App\Models\SalesOrderQuantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PlanningPeriodService
{
    public function range(string $start, string $end): array
    {
        $first = CarbonImmutable::parse($start)->startOfMonth();
        $last = CarbonImmutable::parse($end)->startOfMonth();
        if ($last->lt($first) || $first->diffInMonths($last) > 119) {
            throw ValidationException::withMessages(['end_month' => 'Rentang harus berurutan, maksimal 120 bulan.']);
        }
        $months = [];
        for ($month = $first; $month->lte($last); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m-d');
        }

        return $months;
    }

    public function selected(string $start, string $end): Collection
    {
        $months = $this->range($start, $end);
        $existing = PlanningPeriod::whereIn('month', $months)->get()->keyBy(fn ($period) => $period->month->format('Y-m-d'));

        return collect($months)->map(fn ($month) => $existing->get($month) ?? new PlanningPeriod(['month' => $month]));
    }

    public function currentMonths(string $type = 'SO'): array
    {
        if ($type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Hanya SO yang memiliki periode bulanan.']);
        }
        $quantities = SalesOrderQuantity::current()->whereHas('row.batch', fn ($query) => $query->where('type', 'SO')->whereNotNull('committed_at'));

        return PlanningPeriod::whereIn('id', $quantities->select('planning_period_id')->distinct())
            ->orderBy('month')->pluck('month')->map(fn ($month) => $month->format('Y-m-d'))->all();
    }

    public function validateMode(string $type, array $data): array
    {
        if ($type !== 'SO' || ! in_array($data['mode'] ?? null, ['upsert', 'continue', 'revise'], true)) {
            return ['Mode SO tidak valid.'];
        }
        $months = $this->range($data['base_month'], $data['end_month']);
        $current = $this->currentMonths();
        $errors = [];
        foreach ($months as $month) {
            if ($data['mode'] === 'continue' && in_array($month, $current, true)) {
                $errors[] = "Bulan $month sudah memiliki SO aktif. Gunakan Tambah/perbarui SO atau Revisi bulan.";
            }
            if ($data['mode'] === 'revise' && ! in_array($month, $current, true)) {
                $errors[] = "Bulan $month belum memiliki SO aktif. Gunakan Tambah bulan atau Tambah/perbarui SO.";
            }
        }

        return $errors;
    }

    public function extend(array $months): void
    {
        foreach ($months as $month) {
            PlanningPeriod::firstOrCreate(['month' => $month]);
        }
    }
}
