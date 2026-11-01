<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

abstract class BaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->is_active;
    }

    public function messages(): array
    {
        return [
            '*.required' => 'Kolom :attribute wajib diisi.',
            '*.unique' => ':attribute sudah digunakan.',
            '*.numeric' => ':attribute harus berupa angka.',
            '*.min' => 'Nilai :attribute terlalu kecil.',
            '*.exists' => ':attribute tidak ditemukan.',
            '*.date_format' => 'Format :attribute tidak sesuai.',
            'confirmed' => 'Konfirmasi tidak cocok.',
            'file.max' => 'Ukuran file melebihi batas aplikasi.',
        ];
    }
}
