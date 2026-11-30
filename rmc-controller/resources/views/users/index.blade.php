@extends('layouts.app')
@section('title', 'Pengguna')
@section('content')
    <x-page-header title="Pengguna" section="Administrasi" subtitle="Kelola akun internal dan role akses aplikasi.">
        @can('admin')
        <a class="btn btn-primary" href="{{ route('users.create') }}">
            <i class="bi bi-plus-lg"></i>
            Tambah pengguna
        </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label for="q" class="form-label">Nama / email</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" placeholder="Cari pengguna…" />
            </div>
            <button class="btn btn-primary" type="submit">Cari</button>
        </form>
        <x-table>
            <thead>
                <tr>
                    <th>Nama</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Gudang</th>
                    <th>Status</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($users as $user)
                    <tr>
                        <td class="fw-semibold">{{ $user->name }}</td>
                        <td>{{ $user->email }}</td>
                        <td>
                            @foreach ($user->roles as $role)
                                <span class="badge badge-soft-blue me-1">{{ $role->name }}</span>
                            @endforeach
                        </td>
                        <td>{{ $user->warehouse ? $user->warehouse->code.' · '.$user->warehouse->name : '—' }}</td>
                        <td><x-status-badge :status="$user->is_active ? 'active' : 'inactive'" /></td>
                        <td>
                            <a class="btn btn-light btn-sm" href="{{ route('users.show', $user) }}">Detail</a>
                            @can('admin')
                                <a class="btn btn-light btn-sm" href="{{ route('users.edit', $user) }}">Edit</a>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <x-pagination :records="$users" />
    </div>
@endsection
