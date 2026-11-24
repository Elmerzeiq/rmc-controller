@extends('layouts.app')
@section('title', 'Role & permission')
@section('content')
    <x-page-header
        title="Role & permission"
        section="Administrasi"
        subtitle="Satu sistem hak akses untuk seluruh workspace."
    >
        @can('admin')
        <a class="btn btn-primary" href="{{ route('roles.create') }}">
            <i class="bi bi-plus-lg"></i>
            Tambah role
        </a>
        @endcan
    </x-page-header>
    <div class="row g-4">
        @foreach ($roles as $role)
            <div class="col-lg-4">
                <x-card :title="$role->name">
                    <div class="d-flex justify-content-between mb-3">
                        <span class="small text-secondary">{{ $role->users_count }} pengguna</span>
                        @if ($role->is_system)
                            <span class="badge badge-soft-gray">Role sistem</span>
                        @endif
                    </div>
                    @foreach ($role->permissions as $permission)
                        <div class="small mb-2">
                            <i class="bi bi-check2 text-success me-2"></i>
                            {{ $permission->label }}
                        </div>
                    @endforeach
                    @can('admin')
                        <a class="btn btn-light btn-sm mt-3" href="{{ route('roles.edit', $role) }}">
                            <i class="bi bi-sliders"></i>
                            Kelola permission
                        </a>
                    @endcan
                </x-card>
            </div>
        @endforeach
    </div>
@endsection
