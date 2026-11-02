<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class PlanningCycleRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('planning.manage');
    }

    public function rules(): array
    {
        $cycle = $this->route('cycle');

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('planning_cycles', 'name')->ignore($cycle?->id)],
            'base_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['required', 'date_format:Y-m', 'after_or_equal:base_month'],
            'is_active' => ['required', 'boolean'],
            'revision' => $cycle ? ['required', 'integer', 'min:0'] : ['prohibited'],
        ];
    }
}
