@extends('layouts.app')
@section('title', 'Ganti password')
@section('content')
    <x-page-header title="Ganti password" section="Akun" subtitle="Verifikasi password lama untuk mengganti password akun Anda." />
    <x-card>
        <form method="POST" action="{{ route('account.password.update') }}">
            @csrf
            @method('PUT')
            <x-form.input name="current_password" type="password" label="Password lama" required autocomplete="current-password" autofocus />
            <x-form.input name="password" type="password" label="Password baru" required autocomplete="new-password" />
            <x-form.input name="password_confirmation" type="password" label="Konfirmasi password baru" required autocomplete="new-password" />
            <p class="small text-secondary">Minimal 12 karakter, mengandung huruf besar, huruf kecil, dan angka. Setelah berhasil, silakan login kembali.</p>
            <button class="btn btn-primary" type="submit">Simpan password baru</button>
        </form>
    </x-card>
@endsection