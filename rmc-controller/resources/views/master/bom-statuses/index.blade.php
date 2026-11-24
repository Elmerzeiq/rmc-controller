@extends('layouts.app')
@section('title', 'Master Status BOM')
@section('content')
    <x-page-header :title="'Master Status BOM'" section="Master data" subtitle="Kelola daftar nama Status BOM.">
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('bom-statuses.create') }}">
                <i class="bi bi-plus-lg"></i>
                Tambah Status BOM
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Nama Status BOM</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" maxlength="255" placeholder="Cari Status BOM" />
            </div>
            <x-pagination :records="$records" controls />
            <button class="btn btn-primary" type="submit">Cari</button>
            <a class="btn btn-light" href="{{ route('bom-statuses.index') }}">Reset</a>
        </form>
        @if ($records->count())
            <x-table :columns="['_number' => 'No', 'name' => 'Nama Status BOM', '_actions' => 'Aksi']">
                <tbody>
                    @foreach ($records as $record)
                        <tr>
                            <td class="table-row-number" data-row-number>{{ $records->firstItem() + $loop->index }}</td>
                            <td class="fw-semibold">{{ $record->name }}</td>
                            <td>
                                <div class="d-flex gap-2">
                                    @can('master.manage')
                                        <a class="btn btn-light btn-sm" href="{{ route('bom-statuses.edit', $record->id) }}">Edit</a>
                                    @endcan
                                    @can('admin')
                                        <form method="POST" action="{{ route('bom-statuses.destroy', $record->id) }}" data-confirm="Hapus Status BOM {{ $record->name }}?">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="confirmed" value="1" />
                                            <button class="btn btn-outline-danger btn-sm" type="submit" aria-label="Hapus Status BOM {{ $record->name }}">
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
            <x-empty-state icon="list-ul" title="Belum ada Status BOM pada filter ini" message="Tambahkan data atau ubah pencarian." />
        @endif
    </div>
@endsection
