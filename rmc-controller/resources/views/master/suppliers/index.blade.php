@extends('layouts.app')
@section('title', 'Master Supplier')
@section('content')
    <x-page-header :title="'Master Supplier'" section="Master data" subtitle="Kelola daftar nama Supplier.">
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('suppliers.create') }}">
                <i class="bi bi-plus-lg"></i>
                Tambah Supplier
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Nama Supplier</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" maxlength="255" placeholder="Cari Supplier" />
            </div>
            <x-pagination :records="$records" controls />
            <button class="btn btn-primary" type="submit">Cari</button>
            <a class="btn btn-light" href="{{ route('suppliers.index') }}">Reset</a>
        </form>
        @if ($records->count())
            <x-table :columns="['_number' => 'No', 'name' => 'Nama Supplier', '_actions' => 'Aksi']">
                <tbody>
                    @foreach ($records as $record)
                        <tr>
                            <td class="table-row-number" data-row-number>{{ $records->firstItem() + $loop->index }}</td>
                            <td class="fw-semibold">{{ $record->name }}</td>
                            <td>
                                <div class="d-flex gap-2">
                                    @can('master.manage')
                                        <a class="btn btn-light btn-sm" href="{{ route('suppliers.edit', $record->id) }}">Edit</a>
                                    @endcan
                                    @can('admin')
                                        <form method="POST" action="{{ route('suppliers.destroy', $record->id) }}" data-confirm="Hapus Supplier {{ $record->name }}?">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="confirmed" value="1" />
                                            <button class="btn btn-outline-danger btn-sm" type="submit" aria-label="Hapus Supplier {{ $record->name }}">
                                                <i class="bi bi-trash" aria-hidden="true"></i>
                                                Hapus
                                            </button>
                                        </form>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$records" detailed />
        @else
            <x-empty-state icon="list-ul" title="Belum ada Supplier pada filter ini" message="Tambahkan data atau ubah pencarian." />
        @endif
    </div>
@endsection
