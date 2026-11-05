<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ImportCalculationRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        $targets = $this->routeIs('calculation-import.targets.update');
        $rules = [
            'revision' => ['required', 'integer', 'min:0'],
            'planning_revision' => ['required', 'integer', 'min:0'],
            'period' => [$targets ? 'nullable' : 'required', 'integer', Rule::exists('planning_periods', 'id')],
        ];

        return $targets ? [...$rules,
            'targets' => ['required', 'array', 'min:1'],
            'targets.*' => ['nullable', 'string', 'regex:/^\d{1,6}([.,]\d{1,6})?$/D'],
        ] : [...$rules,
            'material_key' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'opening_stock' => ['nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_scalar($this->input('opening_stock'))) {
            $value = trim((string) $this->input('opening_stock'));
            $this->merge(['opening_stock' => $value === '' ? null : $value]);
        }
        if (is_array($targets = $this->input('targets'))) {
            foreach ($targets as $id => $value) {
                if (is_scalar($value)) {
                    $targets[$id] = trim((string) $value) === '' ? null : trim((string) $value);
                }
            }
            $this->merge(['targets' => $targets]);
        }
    }

    public function messages(): array
    {
        return [...parent::messages(), '*.regex' => ':attribute harus angka positif atau nol, memakai koma atau titik desimal tanpa pemisah ribuan (maksimal 6 desimal).'];
    }
}
