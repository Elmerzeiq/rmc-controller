@extends('layouts.app')
@section('title', 'Master Gudang')
@section('content')
    <x-page-header title="Master Gudang" section="Master data" subtitle="Kelola lokasi stok A3 dan penugasan pengguna.">
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('warehouses.create') }}"><i class="bi bi-plus-lg"></i>Tambah gudang</a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Kode / nama / alamat</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" placeholder="Cari gudang" />
            </div>
            <div>
                <label class="form-label" for="active">Status</label>
                <select class="form-select" name="active" id="active">
                    <option value="">Semua status</option>
                    <option value="1" @selected(request('active') === '1')>Aktif</option>
                    <option value="0" @selected(request('active') === '0')>Nonaktif</option>
                </select>
            </div>
            <x-pagination :records="$warehouses" controls />
            <button class="btn btn-primary" type="submit">Terapkan</button>
            <a class="btn btn-light" href="{{ route('warehouses.index') }}">Reset</a>
        </form>
        @if ($warehouses->count())
            <x-table :columns="['_number' => 'No', 'code' => 'Kode', 'name' => 'Nama gudang', 'address' => 'Alamat', 'is_active' => 'Status', 'users_count' => 'Pengguna', '_actions' => 'Aksi']" default-sort="code">
                <tbody>
                    @foreach ($warehouses as $warehouse)
                        <tr>
                            <td>{{ $warehouses->firstItem() + $loop->index }}</td>
                            <td class="code fw-semibold">{{ $warehouse->code }}</td>
                            <td>{{ $warehouse->name }}</td>
                            <td>{{ $warehouse->address ?: '—' }}</td>
                            <td><x-status-badge :status="$warehouse->is_active ? 'active' : 'inactive'" /></td>
                            <td>{{ $warehouse->users_count }}</td>
                            <td><div class="d-flex gap-2">
                                @can('master.manage')<a class="btn btn-light btn-sm" href="{{ route('warehouses.edit', $warehouse) }}">Edit</a>@endcan
                                @can('admin')
                                    @if ($warehouse->users_count === 0 && ! $warehouse->stocks()->exists())
                                        <form method="POST" action="{{ route('warehouses.destroy', $warehouse) }}" data-confirm="Hapus gudang {{ $warehouse->code }}?">
                                            @csrf @method('DELETE')
                                            <input type="hidden" name="confirmed" value="1" />
                                            <button class="btn btn-outline-danger btn-sm" type="submit">Hapus</button>
                                        </form>
                                    @endif
                                @endcan
                            </div></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$warehouses" detailed />
        @else
            <x-empty-state icon="building" title="Belum ada gudang" message="Tambahkan gudang agar stok A3 dapat dipisahkan per lokasi." />
        @endif
    </div>
@endsection
