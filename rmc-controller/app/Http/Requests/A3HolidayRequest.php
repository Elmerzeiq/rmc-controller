<?php

namespace App\Http\Requests;

class A3HolidayRequest extends A3RevisionRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:100'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('name') && is_scalar($this->input('name'))) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
    }
}
