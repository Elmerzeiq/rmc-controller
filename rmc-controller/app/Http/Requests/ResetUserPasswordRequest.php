<?php

namespace App\Http\Requests;

class ResetUserPasswordRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('admin');
    }

    public function messages(): array
    {
        return ['password.missing' => 'Perubahan password wajib menggunakan OTP email.',
            'password_confirmation.missing' => 'Gunakan alur OTP untuk menetapkan password baru.'];
    }

    public function rules(): array
    {
        return ['password' => ['missing'], 'password_confirmation' => ['missing']];
    }
}
