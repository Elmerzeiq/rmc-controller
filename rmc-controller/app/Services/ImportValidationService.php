<?php

namespace App\Services;

class ImportValidationService
{
    public function normalizeDecimal(mixed $value, bool $allowDecimalComma = false): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = preg_replace('/^\s+|\s+$/u', '', $value) ?? $value;

        return $allowDecimalComma ? str_replace(',', '.', $value) : $value;
    }

    public function normalizeSoQuantity(mixed $value): mixed
    {
        $value = $this->normalizeDecimal($value, true);

        return $value === null || $value === '' ? '0' : $value;
    }

    public function soQuantity(mixed $value, string $header, array &$errors, bool $roundFractions = true): ?string
    {
        $quantity = $this->number($this->normalizeSoQuantity($value), $header, $errors, false, true);
        if ($quantity === null) {
            return null;
        }
        $integer = ImportCalculationFormula::roundToInteger($quantity);
        if (! $roundFractions && bccomp($quantity, $integer, 6) !== 0) {
            $errors[] = "$header harus berupa bilangan bulat tidak negatif.";

            return null;
        }
        if (bccomp($integer, '999999999999', 0) > 0) {
            $errors[] = "$header setelah pembulatan melebihi batas jumlah.";

            return null;
        }

        return bcadd($integer, '0', 6);
    }
    public function number(
        mixed $value,
        string $header,
        array &$errors,
        bool $optional = false,
        bool $allowDecimalComma = false,
        int $maxDecimals = 6,
    ): ?string {
        $value = $this->normalizeDecimal($value, $allowDecimalComma);
        if ($optional && ($value === null || $value === '')) {
            return null;
        }
        $normalized = is_scalar($value) ? trim((string) $value) : '';
        if (str_contains($normalized, '.')) {
            [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
            $fraction = rtrim($fraction, '0');
            $normalized = $whole.($fraction === '' ? '' : '.'.$fraction);
        }
        $decimalPattern = $maxDecimals > 0 ? '(?:\\.\\d{1,'.$maxDecimals.'})?' : '';
        if (
            ! is_scalar($value) ||
            ! preg_match('/^\\d+'.$decimalPattern.'$/D', $normalized) ||
            ! is_finite((float) $normalized) ||
            (float) $normalized > 999999999999
        ) {
            $errors[] = "$header: angka wajib valid, tidak negatif, maksimum $maxDecimals desimal. Sel kosong bukan nol.";

            return null;
        }

        return bcadd($normalized, '0', 6);
    }

    public function bomSnp(mixed $value, string $header, array &$errors): ?string
    {
        $snp = $this->number($value, $header, $errors, false, true, 0);
        if ($snp !== null && bccomp($snp, '0', 6) <= 0) {
            $errors[] = "$header harus berupa bilangan bulat lebih dari nol.";

            return null;
        }

        return $snp;
    }
    public function bomUse(mixed $value, string $header, array &$errors, bool $roundExcessDecimals = false): ?string
    {
        if (is_string($value)) {
            $value = preg_replace('/^\s+|\s+$/u', '', $value) ?? $value;
            if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d+)?$/D', $value)) {
                $value = str_replace('.', '', $value);
            }
        }
        $value = $this->normalizeDecimal($value, true);
        if (
            $roundExcessDecimals &&
            is_scalar($value) &&
            is_numeric($value) &&
            is_finite((float) $value) &&
            (float) $value >= 0 &&
            (float) $value <= 999999999999
        ) {
            $value = number_format((float) $value, 4, '.', '');
        }

        return $this->number($value, $header, $errors, false, true, 4);
    }

    public function integer(
        mixed $value,
        string $header,
        array &$errors,
        bool $optional = false,
        int $minimum = 1,
        int $maximum = 4294967295,
    ): ?int {
        if ($optional && ($value === null || (is_string($value) && trim($value) === ''))) {
            return null;
        }
        if (is_string($value) && preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/D', trim($value))) {
            $value = str_replace('.', '', trim($value));
        }
        $valid = is_int($value) ||
            (is_float($value) && is_finite($value) && floor($value) === $value) ||
            (is_string($value) && preg_match('/^\\d+(?:\\.0+)?$/D', trim($value)));
        if (! $valid || (float) $value < $minimum || (float) $value > $maximum) {
            $errors[] = "$header: harus berupa bilangan bulat antara $minimum dan $maximum.";

            return null;
        }

        return (int) $value;
    }

    public function text(mixed $value, string $header, array &$errors, bool $required = false, int $maxLength = 255): ?string
    {
        if (is_array($value) || is_object($value)) {
            $errors[] = "$header: format teks tidak valid.";

            return null;
        }
        $text = preg_replace('/^\s+|\s+$/u', '', (string) $value) ?? trim((string) $value);
        if ($required && $text === '') {
            $errors[] = "$header wajib diisi.";
        }
        if (mb_strlen($text) > $maxLength) {
            $errors[] = "$header lebih dari $maxLength karakter.";
        }

        return $text === '' ? null : $text;
    }
}
