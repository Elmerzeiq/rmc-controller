@extends('layouts.app')
@section('title', $user->name)
@section('content')
    <x-page-header :title="$user->name" section="Pengguna" :subtitle="$user->email">
        <a class="btn btn-light" href="{{ route('users.index') }}">Kembali</a>
        @can('admin')
            <a class="btn btn-primary" href="{{ route('users.edit', $user) }}">Edit pengguna</a>
        @endcan
    </x-page-header>
    <div class="row g-4">
        <div class="col-lg-5">
            <x-card title="Akun">
                <div class="mb-3"><x-status-badge :status="$user->is_active ? 'active' : 'inactive'" /></div>
                <div class="small text-secondary mb-2">Role akses</div>
                @foreach ($user->roles as $role)
                    <span class="badge badge-soft-blue me-1">{{ $role->name }}</span>
                @endforeach
                <div class="small text-secondary mt-4 mb-1">Gudang</div>
                <div>{{ $user->warehouse ? $user->warehouse->code.' · '.$user->warehouse->name : 'Semua gudang' }}</div>
                <div class="small text-secondary mt-4">Dibuat {{ $user->created_at->format('d M Y H:i') }}</div>
            </x-card>
        </div>
        <div class="col-lg-7">
            <x-card title="Permission efektif">
                @foreach ($user->roles->flatMap->permissions->unique('id') as $permission)
                    <div class="d-flex gap-2 mb-2 small">
                        <i class="bi bi-check2 text-success"></i>
                        {{ $permission->label }}
                    </div>
                @endforeach
                @if ($user->hasRole('Admin'))
                    <div class="small mt-3">
                        <i class="bi bi-shield-lock me-2"></i>
                        Administrasi pengguna dan role
                    </div>
                @endif
            </x-card>
        </div>
    </div>
    @can('admin')
        <div class="mt-4">
            <x-card title="Reset password pengguna">
                <p class="text-secondary small">Tetapkan password baru untuk pengguna ini. Masukkan password akun Admin Anda untuk mengonfirmasi. Sesi database pengguna akan dicabut.</p>
                <form method="POST" action="{{ route('users.password.reset', $user) }}">
                    @csrf
                    @method('PUT')
                    <x-form.input name="current_password" type="password" label="Password Admin Anda" required autocomplete="current-password" />
                    <x-form.input name="password" type="password" label="Password baru pengguna" required autocomplete="new-password" />
                    <x-form.input name="password_confirmation" type="password" label="Konfirmasi password baru" required autocomplete="new-password" />
                    <p class="small text-secondary">Minimal 12 karakter, mengandung huruf besar, huruf kecil, dan angka.</p>
                    <button class="btn btn-warning" type="submit" @disabled(! $user->is_active)>Reset password pengguna</button>
                </form>
            </x-card>
        </div>
    @endcan
@endsection
