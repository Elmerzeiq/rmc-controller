<?php

namespace App\Services;

use App\Models\PlanningCycle;
use App\Models\PlanningPeriod;
use App\Models\SalesOrderQuantity;
use Carbon\CarbonImmutable;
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
        $result = [];
        for ($m = $first; $m->lte($last); $m = $m->addMonth()) {
            $result[] = $m->format('Y-m-d');
        }

        return $result;
    }

    public function currentMonths(string $type, int $cycle): array
    {
        if ($type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Hanya SO yang memiliki periode bulanan.']);
        }
        $q = SalesOrderQuantity::current()->whereHas('row', fn ($q) => $q->where('planning_cycle_id', $cycle));

        return PlanningPeriod::whereIn('id', $q->select('planning_period_id')->distinct())
            ->orderBy('month')
            ->pluck('month')
            ->map(fn ($m) => $m->format('Y-m-d'))
            ->all();
    }

    public function validateMode(string $type, array $data, ?PlanningCycle $cycle): array
    {
        if (! in_array($data['mode'], ['new', 'upsert', 'continue', 'revise'], true)) {
            return ['Mode import SO tidak valid.'];
        }
        $errors = [];
        $months = $this->range($data['base_month'], $data['end_month']);
        if ($data['mode'] === 'new') {
            if ($cycle) {
                $errors[] = 'Siklus baru tidak boleh memakai siklus yang sudah ada.';
            }
            if (PlanningCycle::where('name', $data['cycle_name'] ?? '')->exists()) {
                $errors[] = 'Nama siklus sudah dipakai.';
            }

            return $errors;
        }
        if (! $cycle || ! $cycle->is_active) {
            return ['Pilih siklus aktif.'];
        }
        try {
            $this->range(
                min($cycle->base_month->format('Y-m-d'), $months[0]),
                max($cycle->end_month->format('Y-m-d'), end($months)),
            );
        } catch (ValidationException) {
            return ['Rentang gabungan planning cycle maksimal 120 bulan.'];
        }
        if ($data['mode'] === 'upsert') {
            return [];
        }
        if ($months[0] < $cycle->base_month->format('Y-m-d')) {
            $errors[] = 'Periode tidak boleh mendahului Base Month siklus.';
        }
        $current = $this->currentMonths($type, $cycle->id);
        if ($data['mode'] === 'revise') {
            foreach ($months as $m) {
                if (! in_array($m, $current, true)) {
                    $errors[] = "Revisi $type tidak tersedia pada $m; gunakan lanjut periode untuk data baru.";
                }
            }
        } else {
            foreach ($months as $m) {
                if (in_array($m, $current, true)) {
                    $errors[] = "Data $type untuk $m sudah ada. Gunakan mode revisi.";
                }
            }
            $expected = count($current)
                ? CarbonImmutable::parse(end($current))->addMonth()->format('Y-m-d')
                : $cycle->base_month->format('Y-m-d');
            if ($months[0] !== $expected) {
                $errors[] = "Periode $type harus berurutan mulai $expected.";
            }
        }
        $last = $cycle->periods()->orderByDesc('month')->first();
        if ($last && $months[0] > $last->month->addMonth()->format('Y-m-d')) {
            $errors[] = 'Rentang melompati periode siklus.';
        }

        return array_unique($errors);
    }

    public function extend(PlanningCycle $cycle, array $months): void
    {
        $all = $this->range(
            min($cycle->base_month->format('Y-m-d'), $months[0]),
            max($cycle->end_month->format('Y-m-d'), end($months)),
        );
        foreach ($all as $m) {
            $cycle->periods()->firstOrCreate(['month' => $m]);
        }
        $cycle->update(['base_month' => $all[0], 'end_month' => end($all)]);
    }
}
