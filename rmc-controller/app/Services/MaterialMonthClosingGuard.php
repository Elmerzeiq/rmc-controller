<?php

namespace App\Services;

use App\Models\MaterialMonthClosing;
use Illuminate\Validation\ValidationException;

class MaterialMonthClosingGuard
{
    private static ?array $importClosings = null;

    /** A snapshot is safe only while the caller holds the planning/master write lock. */
    public function forImport(callable $callback): mixed
    {
        if (self::$importClosings !== null) {
            return $callback();
        }
        self::$importClosings = ['keys' => [], 'scopes' => []];
        try {
            foreach (MaterialMonthClosing::closed()->with('lines:id,material_month_closing_id,material_key')->lazyById(50) as $closing) {
                $month = $closing->month->format('Y-m-d');
                self::$importClosings['scopes'][$month.'|'.$closing->source] = true;
                foreach ($closing->lines as $line) {
                    self::$importClosings['keys'][$line->material_key] = max($month, self::$importClosings['keys'][$line->material_key] ?? '');
                }
            }

            return $callback();
        } finally {
            self::$importClosings = null;
        }
    }

    public function sourceForMaterial(string $erp, ?string $unit, string $key): ?string
    {
        foreach (['IMPORT', 'LOCAL'] as $source) {
            if (hash_equals(app(ImportCalculationService::class)->key($erp, $unit, $source), $key)) {
                return $source;
            }
        }

        return null;
    }

    public function isMaterialLocked(string $month, string $key, ?string $source = null): bool
    {
        if (self::$importClosings !== null) {
            return (self::$importClosings['keys'][$key] ?? '') >= $month ||
                ($source !== null && isset(self::$importClosings['scopes'][$month.'|'.$source]));
        }

        // Earlier transactions can change a closed month's carried beginning.
        return MaterialMonthClosing::closed()->where(function ($query) use ($month, $key, $source) {
            $query->where(fn ($history) => $history->where('month', '>=', $month)
                ->whereHas('lines', fn ($lines) => $lines->where('material_key', $key)));
            if ($source !== null) {
                // The entire closed scope is protected, including materials added after closing.
                $query->orWhere(fn ($scope) => $scope->whereDate('month', $month)->where('source', $source));
            }
        })->exists();
    }

    public function assertMaterialWritable(string $month, string $key, ?string $source = null): void
    {
        if ($this->isMaterialLocked($month, $key, $source)) {
            throw ValidationException::withMessages([
                'closing' => 'Material terkait bulan yang sudah ditutup. Buka kembali penutupan terbaru untuk SOURCE ini sebelum mengubah data.',
            ]);
        }
    }

    public function assertCalendarWritable(string $month): void
    {
        if (MaterialMonthClosing::closed()->whereDate('month', $month)->exists()) {
            throw ValidationException::withMessages([
                'closing' => 'Kalender bulan yang sudah ditutup tidak dapat diubah. Buka kembali penutupan IMPORT dan LOCAL bulan tersebut terlebih dahulu.',
            ]);
        }
    }
}
