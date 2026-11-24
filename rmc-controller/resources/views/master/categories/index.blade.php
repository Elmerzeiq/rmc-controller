@extends('layouts.app')
@section('title', 'Master Kategori')
@section('content')
    <x-page-header title="Master Kategori" section="Master data" subtitle="Kelola daftar nama kategori.">
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('categories.create') }}">
                <i class="bi bi-plus-lg"></i>
                Tambah kategori
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Nama kategori</label>
                <input class="form-control" name="q" id="q" value="{{ request('q') }}" placeholder="Cari kategori" />
            </div>
            <x-pagination :records="$categories" controls />
            <button class="btn btn-primary" type="submit">Cari</button>
            <a class="btn btn-light" href="{{ route('categories.index') }}">Reset</a>
        </form>
        @if ($categories->count())
            <x-table :columns="['_number' => 'No', 'name' => 'Nama kategori', '_actions' => 'Aksi']">
                <tbody>
                    @foreach ($categories as $category)
                        <tr>
                            <td class="table-row-number" data-row-number>{{ $categories->firstItem() + $loop->index }}</td>
                            <td class="fw-semibold">{{ $category->name }}</td>
                            <td>
                                <div class="d-flex gap-2">
                                    @can('master.manage')
                                        <a class="btn btn-light btn-sm" href="{{ route('categories.edit', $category) }}">Edit</a>
                                    @endcan
                                    @can('admin')
                                        <form
                                            method="POST"
                                            action="{{ route('categories.destroy', $category) }}"
                                            data-confirm="Hapus kategori {{ $category->name }}?"
                                        >
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="confirmed" value="1" />
                                            <button
                                                class="btn btn-outline-danger btn-sm"
                                                type="submit"
                                                aria-label="Hapus kategori {{ $category->name }}"
                                            >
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
            <x-pagination :records="$categories" detailed />
        @else
            <x-empty-state icon="tags" title="Belum ada kategori pada filter ini" message="Tambahkan kategori atau ubah pencarian." />
        @endif
    </div>
@endsection
