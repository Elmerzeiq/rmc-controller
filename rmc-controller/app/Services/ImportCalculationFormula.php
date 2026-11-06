<?php

namespace App\Services;

class ImportCalculationFormula
{
    public static function format(?string $value): string
    {
        if ($value === null) {
            return '—';
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = preg_replace('/\\B(?=(\\d{3})+(?!\\d))/', '.', $whole);
        $fraction = rtrim($fraction, '0');

        return $whole.($fraction === '' ? '' : ','.$fraction);
    }

    public function calculate(?string $opening, ?string $forecast, ?string $next, ?string $target, ?string $snp): array
    {
        $empty = ['plan' => null, 'stock_end' => null, 'stock_level' => null];
        if ($opening === null) {
            return [...$empty, 'error' => 'Isi stock end bulan sebelumnya.'];
        }
        if ($forecast === null) {
            return [...$empty, 'error' => 'Forecast bulan ini belum tersedia.'];
        }
        if ($next === null) {
            return [...$empty, 'error' => 'Forecast bulan berikutnya belum tersedia.'];
        }
        if ($target === null) {
            return [...$empty, 'error' => 'Isi target level stok.'];
        }
        if ($snp === null || bccomp($snp, '0', 6) <= 0 || bccomp($snp, bcadd($snp, '0', 0), 6) !== 0) {
            return [...$empty, 'error' => 'SNP harus satu bilangan bulat positif. Samakan SNP pada BOM material dan UNIT ini.'];
        }
        $need = bcsub(bcadd($forecast, bcmul($target, $next, 12), 12), $opening, 12);
        $plan = '0';
        if (bccomp($need, '0', 12) > 0) {
            $packs = bcdiv($need, $snp, 0);
            if (bccomp(bcmul($packs, $snp, 12), $need, 12) < 0) {
                $packs = bcadd($packs, '1', 0);
            }
            $plan = bcmul($packs, $snp, 0);
        }
        $end = bcsub(bcadd($opening, $plan, 6), $forecast, 6);

        return ['plan' => $plan, 'stock_end' => $end,
            'stock_level' => bccomp($next, '0', 6) > 0 ? bcdiv($end, $next, 6) : null, 'error' => null];
    }
}
