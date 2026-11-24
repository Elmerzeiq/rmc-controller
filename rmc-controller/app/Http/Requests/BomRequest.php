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
            $required = in_array($field, ['part_no_fg_erp', 'part_no_erp', 'source'], true);
            $presenceRule = 'nullable';
            if ($required) {
                $presenceRule = 'required';
            }
            if ($field === 'ukuran_material') {
                $minimum = 1;
                $maximum = 4294967295;
                $rules[$field] = [
                    $presenceRule,
                    'integer',
                    'min:'.$minimum,
                    'max:'.$maximum,
                ];
            } elseif (in_array($field, ['snp', 'use', 'rasio_ng', 'price'], true)) {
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
        $rules['category'] = ['nullable', 'string', 'max:100'];
        $rules['source'][] = Rule::in(['LOCAL', 'IMPORT']);
        $rules['unit'] = ['nullable', 'string', 'max:32', Rule::exists('units', 'code')->where('is_active', true)];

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
        $use = $this->input('use');
        if ($use === null || $use === '') {
            $use = '0';
            $this->merge(['use' => $use]);
        }
        if (is_string($use)) {
            $use = trim($use);
            if (preg_match('/^\\d{1,3}(?:\\.\\d{3})+(?:,\\d{1,4})?$/D', $use)) {
                $use = str_replace('.', '', $use);
            }
            $this->merge(['use' => str_replace(',', '.', $use)]);
        }
        $size = $this->input('ukuran_material');
        if (is_string($size) && preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/D', $size)) {
            $this->merge(['ukuran_material' => str_replace('.', '', $size)]);
        }
        foreach (['snp', 'rasio_ng', 'price'] as $field) {
            if ($this->has($field)) {
                $value = $this->input($field);
                if ($field === 'price' && is_string($value)) {
                    $value = trim($value);
                    if (str_contains($value, ',') && preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,6}$/D', $value)) {
                        $value = str_replace('.', '', $value);
                    } elseif (preg_match('/^\d{1,3}(?:\.\d{3}){2,}$/D', $value)) {
                        $value = str_replace('.', '', $value);
                    }
                }
                $this->merge([
                    $field => app(ImportValidationService::class)->normalizeDecimal($value, true),
                ]);
            }
        }
    }
}
