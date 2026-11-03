<?php

namespace App\Http\Requests;

use App\Models\LocalCalculationInput;
use Illuminate\Validation\Rule;

class LocalCalculationRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        $rules = [
            'cycle' => ['required', 'integer', 'exists:planning_cycles,id'],
            'period' => ['required', 'integer', Rule::exists('planning_periods', 'id')->where('planning_cycle_id', $this->integer('cycle'))],
            'revision' => ['required', 'integer', 'min:0'],
            'cycle_revision' => ['required', 'integer', 'min:0'],
            'kind' => ['required', Rule::in(['days', 'material'])],
        ];
        if ($this->input('kind') === 'days') {
            return [...$rules, 'working_days' => ['required', 'integer', 'min:1', 'max:31']];
        }
        $rules += [
            'material_key' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'part_name' => ['nullable', 'string', 'max:255'],
        ];
        foreach (LocalCalculationInput::QUANTITIES as $field) {
            // Decimal comma or point, no thousands separators or scientific notation.
            $rules[$field] = ['nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'];
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach ([...LocalCalculationInput::QUANTITIES, 'part_name', 'supplier'] as $field) {
            $value = $this->input($field);
            if (is_scalar($value)) {
                $text = trim((string) $value);
                $values[$field] = $text === '' ? null : $text;
            }
        }
        $this->merge($values);
    }

    public function messages(): array
    {
        return [...parent::messages(), 'material_key.regex' => 'Identitas material tidak valid.', '*.regex' => ':attribute harus berupa angka tanpa pemisah ribuan, maksimal 14 digit dan 6 desimal.'];
    }
}
