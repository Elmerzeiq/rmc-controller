@extends('layouts.app')
@section('title', $role->exists ? 'Edit role' : 'Tambah role')
@section('content')
    <x-page-header
        :title="$role->exists ? 'Edit role · ' . $role->name : 'Tambah role'"
        section="Administrasi"
        subtitle="Pengelolaan pengguna dan role tetap terbatas kepada role Admin."
    />
    <form method="POST" action="{{ $role->exists ? route('roles.update', $role) : route('roles.store') }}">
        @csrf
        @if ($role->exists)
            @method('PUT')
        @endif
        <div class="row">
            <div class="col-lg-8">
                <x-card title="Role akses">
                    <x-form.input
                        name="name"
                        label="Nama role"
                        :value="$role->name"
                        required
                        maxlength="100"
                        :readonly="$role->is_system"
                    />
                    @if ($role->is_system)
                        @foreach ($role->permissions as $permission)
                            <input type="hidden" name="permissions[]" value="{{ $permission->id }}" />
                        @endforeach
                    @endif
                    <div class="form-label mb-3">Permission</div>
                    <div class="row">
                        @foreach ($permissions as $permission)
                            <div class="col-md-6">
                                <div class="form-check mb-3">
                                    <input
                                        class="form-check-input"
                                        type="checkbox"
                                        id="permission_{{ $permission->id }}"
                                        name="permissions[]"
                                        value="{{ $permission->id }}"
                                        @checked(in_array($permission->id, $role->is_system ? $role->permissions->pluck('id')->all() : old('permissions', $role->exists ? $role->permissions->pluck('id')->all() : [])))
                                        @disabled($role->is_system)
                                    />
                                    <label class="form-check-label small" for="permission_{{ $permission->id }}">
                                        {{ $permission->label }}
                                    </label>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="panel-note mb-4">
                        Profil Admin, Warehouse, dan Viewer ditetapkan sistem. Nama dan permission role sistem tidak dapat diubah.
                        Role tambahan dapat memakai permission yang disesuaikan.
                    </div>
                    <button class="btn btn-primary" type="submit">Simpan role</button>
                    <a class="btn btn-light" href="{{ route('roles.index') }}">Batal</a>
                </x-card>
            </div>
        </div>
    </form>
@endsection
