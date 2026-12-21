@extends('layouts.app')
@section('title', 'Tambah pengguna')
@section('content')
    <x-page-header
        title="Tambah pengguna"
        section="Administrasi"
        subtitle="Buat akun internal dan tetapkan role akses."
    />
    @php
        $warehouseRoleId = $roles->firstWhere('name', 'Warehouse')?->id;
        $selectedRoleId = collect(old('roles', $user->roles->pluck('id')->all()))->first();
        $needsWarehouse = $warehouseRoleId !== null && (string) $selectedRoleId === (string) $warehouseRoleId;
    @endphp
    <form data-user-warehouse-role="{{ $warehouseRoleId }}" method="POST" action="{{ route('users.store') }}">
        @csrf
        <div class="row g-4">
            <div class="col-lg-7">
                <x-card title="Informasi akun">
                    <x-form.input name="name" label="Nama" :value="$user->name" required maxlength="255" />
                    <x-form.input name="email" type="email" label="Email" :value="$user->email" required maxlength="255" />
                    <div class="row">
                        <div class="col-md-6">
                            <x-form.input
                                name="password"
                                label="Password"
                                type="password"
                                required
                                autocomplete="new-password"
                                help="Minimal 12 karakter, huruf besar/kecil, dan angka."
                            />
                        </div>
                        <div class="col-md-6">
                            <x-form.input
                                name="password_confirmation"
                                label="Ulangi password"
                                type="password"
                                required
                                autocomplete="new-password"
                            />
                        </div>
                    </div>
                    <x-form.select
                        name="is_active"
                        label="Status akun"
                        :options="[1 => 'Aktif', 0 => 'Nonaktif']"
                        :value="1"
                        :placeholder="null"
                        required
                    />
                    <div class="mb-4">
                        <label class="form-label">
                            Role akses
                            <span class="text-danger">*</span>
                        </label>
                        @foreach ($roles as $role)
                            <div class="form-check mb-2">
                                <input
                                    type="radio"
                                    class="form-check-input"
                                    id="role_{{ $role->id }}"
                                    name="roles[]"
                                    required
                                    value="{{ $role->id }}"
                                    @checked((string) $role->id === (string) collect(old('roles', []))->first())
                                />
                                <label class="form-check-label small" for="role_{{ $role->id }}">{{ $role->name }}</label>
                            </div>
                        @endforeach
                    </div>
                    <p class="form-text">Setiap akun hanya memiliki satu role.</p>
                    <div data-user-warehouse-field @if (! $needsWarehouse) hidden @endif>
                    <x-form.select :required="$needsWarehouse" :disabled="! $needsWarehouse" name="warehouse_id" label="Gudang pengguna"
                        :options="$warehouses->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->code . ' · ' . $warehouse->name])->all()"
                        :value="$user->warehouse_id" help="Wajib untuk role Warehouse. User hanya dapat mengakses stok gudang ini." />
                    </div>
                    <button class="btn btn-primary" type="submit">Simpan pengguna</button>
                    <a class="btn btn-light" href="{{ route('users.index') }}">Batal</a>
                </x-card>
            </div>
            <div class="col-lg-5">
                <div class="panel-note">
                    Hak akses berlaku pada backend dan tampilan. Hanya Admin yang dapat mengelola akun atau role. Minimal satu
                    Admin aktif selalu dipertahankan. Password disimpan dengan hashing Laravel.
                </div>
            </div>
        </div>
    </form>
@endsection
