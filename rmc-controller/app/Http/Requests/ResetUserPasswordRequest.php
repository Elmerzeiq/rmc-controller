<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rules\Password;

class ResetUserPasswordRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('admin');
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->mixedCase()->numbers()],
        ];
    }
}
