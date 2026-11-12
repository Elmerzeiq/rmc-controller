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

    public function number(
        mixed $value,
        string $header,
        array &$errors,
        bool $optional = false,
        bool $allowDecimalComma = false,
    ): ?string {
        $value = $this->normalizeDecimal($value, $allowDecimalComma);
        if ($optional && ($value === null || $value === '')) {
            return null;
        }
        if (
            ! is_scalar($value) ||
            ! preg_match('/^\\d+(?:\\.\\d{1,6})?$/D', trim((string) $value)) ||
            ! is_finite((float) $value) ||
            (float) $value > 999999999999
        ) {
            $errors[] = "$header: angka wajib valid, tidak negatif, maksimum 6 desimal. Sel kosong bukan nol.";

            return null;
        }

        return bcadd((string) $value, '0', 6);
    }

    public function integer(mixed $value, string $header, array &$errors, bool $optional = false): ?int
    {
        if ($optional && ($value === null || $value === '')) {
            return null;
        }
        $valid = is_int($value) ||
            (is_float($value) && is_finite($value) && floor($value) === $value) ||
            (is_string($value) && preg_match('/^\\d+(?:\\.0+)?$/D', trim($value)));
        if (! $valid || (float) $value < 0 || (float) $value > 4294967295) {
            $errors[] = "$header: harus berupa bilangan bulat nonnegatif maksimum 4294967295.";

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
