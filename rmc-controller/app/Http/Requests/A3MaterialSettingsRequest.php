<?php

namespace App\Http\Requests;

use App\Models\A3ReportLine;

class A3MaterialSettingsRequest extends A3RevisionRequest
{
    public function authorize(): bool
    {
        return parent::authorize() && (! $this->exists('address') || $this->user()->can('admin'));
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'line_id' => ['required', 'integer', 'exists:a3_report_lines,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'address' => ['nullable', 'string', 'regex:/^\d{1,6}([.]\d{1,2})?$/D', 'numeric', 'max:100000'],
            'minimum_stock' => ['missing'],
            'maximum_stock' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if (! is_string($value)) {
                    $fail('MAX harus berupa bilangan bulat.');

                    return;
                }

                $maximum = str_replace(',', '.', $value);
                if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $maximum)) {
                    $fail('MAX harus angka tidak negatif, maksimal 14 digit dan 6 desimal.');

                    return;
                }

                if (preg_match('/^\d{1,14}$/D', $maximum)) {
                    return;
                }

                $lineId = $this->input('line_id');
                if (is_scalar($lineId) && ctype_digit((string) $lineId)) {
                    $existingMaximum = A3ReportLine::query()->whereKey($lineId)->value('maximum_stock');
                    if ($existingMaximum !== null && bccomp($maximum, $existingMaximum, 6) === 0) {
                        return;
                    }
                }

                $fail('MAX harus berupa bilangan bulat.');
            }],
            'beginning_stock' => ['missing'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach (['address', 'maximum_stock'] as $field) {
            if ($this->exists($field) && is_scalar($this->input($field))) {
                $value = trim((string) $this->input($field));
                if ($field === 'address') {
                    $value = str_replace(',', '.', $value);
                }
                $values[$field] = $value === '' ? null : $value;
            }
        }
        $this->merge($values);
    }

    public function messages(): array
    {
        return [...parent::messages(),
            'minimum_stock.missing' => 'MIN diisi melalui menu Import MIN.',
            'address.regex' => 'Batas overuse harus angka tidak negatif dengan maksimal 2 angka desimal.',
            'address.max' => 'Batas overuse maksimal 100000%.',
            'maximum_stock.regex' => 'MAX harus angka tidak negatif, maksimal 14 digit dan 6 desimal.',
            'beginning_stock.missing' => 'Beginning diisi melalui menu Import Beginning.'];
    }
}
