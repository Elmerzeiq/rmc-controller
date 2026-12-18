<?php

namespace App\Http\Requests;

use App\Services\ExcelHeaderMapper;
use App\Services\ImportValidationService;
use Illuminate\Validation\Rule;

class BomRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('master.manage');
    }

    public function rules(): array
    {
        $rules = ['bom_id' => ['nullable', 'integer', 'exists:bom_master,id']];
        foreach (ExcelHeaderMapper::bomInputFields() as $field) {
            $presenceRule = in_array($field, ['ukuran_material', 'price'], true) ? 'nullable' : 'required';
            if ($field === 'ukuran_material') {
                $minimum = 1;
                $maximum = 4294967295;
                $rules[$field] = [
                    $presenceRule,
                    'integer',
                    'min:'.$minimum,
                    'max:'.$maximum,
                ];
            } elseif ($field === 'snp') {
                $rules[$field] = [
                    $presenceRule, 'numeric', 'min:1', 'max:999999999999',
                    function ($attribute, $value, $fail) {
                        if (! is_scalar($value) || ! preg_match('/^\d+(?:\.0+)?$/D', (string) $value)) {
                            $fail('SNP harus berupa bilangan bulat lebih dari nol.');
                        }
                    },
                ];
            } elseif (in_array($field, ['use', 'rasio_ng', 'price'], true)) {
                $maximumDecimals = $field === 'use' ? 4 : 6;
                $rules[$field] = [
                    $presenceRule,
                    'numeric',
                    'min:0',
                    'max:999999999999',
                    'decimal:0,'.$maximumDecimals,
                ];
            } else {
                $maximumLength = 255;
                if ($field === 'specification') {
                    $maximumLength = 1000;
                }
                $rules[$field] = [
                    $presenceRule,
                    'string',
                    'max:'.$maximumLength,
                ];
            }
        }
        $rules['category'] = ['required', 'string', 'max:100'];
        $rules['source'][] = Rule::in(['LOCAL', 'IMPORT']);
        $rules['unit'] = ['required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/D'];

        return $rules;
    }

    public function attributes(): array
    {
        return array_flip(ExcelHeaderMapper::BOM);
    }

    protected function prepareForValidation(): void
    {
        foreach ($this->all() as $field => $value) {
            if (is_string($value)) {
                $value = trim($value);
                if (in_array($field, ['source', 'unit', 'category', 'div', 'customer', 'supplier_raw', 'status'], true)) {
                    $value = mb_strtoupper($value);
                }
                $this->merge([$field => $value]);
            }
        }
        // Grouped form fields use commas for thousands and a dot for decimals.
        foreach (['use', 'price', 'ukuran_material'] as $field) {
            $value = $this->input($field);
            if (is_string($value) && preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/D', $value)) {
                $this->merge([$field => str_replace(',', '', $value)]);
            }
        }
        // Continue accepting unambiguous values from previously opened forms.
        foreach (['use', 'price', 'ukuran_material'] as $field) {
            $value = $this->input($field);
            if (! is_string($value)) {
                continue;
            }
            $legacy = $field === 'ukuran_material'
                ? '/^\d{1,3}(?:\.\d{3})+$/D'
                : '/^\d{1,3}(?:\.\d{3})+,\d+$/D';
            if (preg_match($legacy, $value)) {
                $this->merge([$field => str_replace(',', '.', str_replace('.', '', $value))]);
            }
        }
        foreach (['snp', 'rasio_ng', 'price', 'use'] as $field) {
            if ($this->has($field)) {
                $this->merge([$field => app(ImportValidationService::class)->normalizeDecimal($this->input($field), true)]);
            }
        }
    }
}
