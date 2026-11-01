<?php

namespace App\Http\Requests;

class ImportCommitRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return ['confirmed' => ['accepted']];
    }
}
