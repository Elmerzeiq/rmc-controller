<?php

namespace App\Http\Requests;

class RevisionCommitRequest extends BaseRequest
{
    public function rules(): array
    {
        return ['token' => ['required', 'uuid'], 'confirmed' => ['accepted']];
    }
}
