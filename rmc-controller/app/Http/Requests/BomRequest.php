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
            $required = in_array($field, ['part_no_fg_erp', 'part_no_erp', 'source', 'use'], true);
            $rules[$field] = $field === 'ukuran_material'
                ? ['nullable', 'integer', 'min:1', 'max:4294967295']
                : (in_array($field, ['snp', 'use', 'rasio_ng', 'price'], true)
                ? [$required ? 'required' : 'nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6']
                : [$required ? 'required' : 'nullable', 'string', $field === 'specification' ? 'max:1000' : 'max:255']);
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
                $this->merge([$field => in_array($field, ['source', 'unit', 'category'], true) ? mb_strtoupper(trim($value)) : trim($value)]);
            }
        }
        if (is_string($this->input('ukuran_material')) &&
            preg_match('/^\\d{1,3}(?:\\.\\d{3})+$/D', $this->input('ukuran_material'))) {
            $this->merge(['ukuran_material' => str_replace('.', '', $this->input('ukuran_material'))]);
        }
        foreach (['snp', 'use', 'rasio_ng', 'price'] as $field) {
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
