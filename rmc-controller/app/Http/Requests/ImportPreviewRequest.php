<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ImportPreviewRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        if ($this->routeIs('imports.bom.*')) {
            return [
                'file' => [
                    'required',
                    'file',
                    'mimes:xlsx,xls',
                    'extensions:xlsx,xls',
                    'max:'.config('rmc.upload_max_kb'),
                ],
            ];
        }

        return [
            'mode' => ['required', Rule::in(['new', 'upsert', 'continue', 'revise'])],
            'planning_cycle_id' => [
                'nullable',
                'required_unless:mode,new',
                Rule::exists('planning_cycles', 'id')->where('is_active', true),
                'prohibited_if:mode,new',
            ],
            'cycle_name' => ['nullable', 'required_if:mode,new', 'string', 'max:255'],
            'base_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['required', 'date_format:Y-m', 'after_or_equal:base_month'],
            'file' => [
                'required',
                'file',
                'mimes:xlsx,xls',
                'extensions:xlsx,xls',
                'max:'.config('rmc.upload_max_kb'),
            ],
            'allow_duplicate' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('imports.so.*') && ! $this->filled('end_month')) {
            $this->merge(['end_month' => $this->input('base_month')]);
        }
    }
}
