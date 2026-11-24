@extends('layouts.app')
@section('title', 'Master Unit')
@section('content')
    <x-page-header
        title="Master Unit"
        section="Master data"
        subtitle="Kelola kode dan nama satuan untuk material BOM."
    >
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('units.create') }}">
                <i class="bi bi-plus-lg"></i>
                Tambah unit
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Kode / nama unit</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" placeholder="Cari unit" />
            </div>
            <div>
                <label class="form-label" for="active">Status</label>
                <select class="form-select" name="active" id="active">
                    <option value="">Semua status</option>
                    <option value="1" @selected(request('active') === '1')>Aktif</option>
                    <option value="0" @selected(request('active') === '0')>Nonaktif</option>
                </select>
            </div>
            <x-pagination :records="$units" controls />
            <button class="btn btn-primary" type="submit">Terapkan</button>
            <a class="btn btn-light" href="{{ route('units.index') }}">Reset</a>
        </form>
        @if ($units->count())
            <x-table :columns="['_number' => 'No', 'code' => 'Kode unit', 'name' => 'Nama unit', 'is_active' => 'Status', 'bom_rows_count' => 'Baris BOM', '_actions' => 'Aksi']" default-sort="code">
                <tbody>
                    @foreach ($units as $unit)
                        <tr>
                            <td class="table-row-number" data-row-number>{{ $units->firstItem() + $loop->index }}</td>
                            <td class="code fw-semibold">{{ $unit->code }}</td>
                            <td>{{ $unit->name }}</td>
                            <td><x-status-badge :status="$unit->is_active ? 'active' : 'inactive'" /></td>
                            <td>{{ $unit->bom_rows_count }}</td>
                            <td>
                                <div class="d-flex gap-2">
                                    @can('master.manage')
                                        <a class="btn btn-light btn-sm" href="{{ route('units.edit', $unit) }}">Edit</a>
                                    @endcan
                                    @can('admin')
                                        @if ($unit->bom_rows_count === 0)
                                            <form
                                                method="POST"
                                                action="{{ route('units.destroy', $unit) }}"
                                                data-confirm="Hapus unit {{ $unit->code }}?"
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="confirmed" value="1" />
                                                <button class="btn btn-outline-danger btn-sm" type="submit">Hapus</button>
                                            </form>
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$units" detailed />
        @else
            <x-empty-state icon="rulers" title="Belum ada unit pada filter ini" message="Tambahkan unit untuk dipilih pada BOM Master." />
        @endif
    </div>
    <div class="panel-note mt-3">
        Jumlah baris mencakup BOM aktif dan riwayatnya. Unit yang masih dipakai BOM aktif tidak dapat dinonaktifkan.
    </div>
@endsection
