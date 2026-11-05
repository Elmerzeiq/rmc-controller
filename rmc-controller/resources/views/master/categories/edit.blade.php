@extends('layouts.app')
@section('title', 'Edit kategori')
@section('content')
    <x-page-header
        title="Edit kategori"
        section="Master data"
        subtitle="Isi nama kategori."
    >
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('categories.index') : url()->previous(route('categories.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('categories.update', $category) }}">
        @csrf
        @method('PUT')
        <x-card title="Data kategori">
            <x-form.input
                name="name"
                label="Nama kategori"
                :value="$category->name"
                maxlength="100"
                placeholder="Masukkan nama kategori"
                help="Nama otomatis menjadi huruf besar."
                data-uppercase
                required
            />
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan kategori</button>
            <a class="btn btn-light" href="{{ route('categories.index') }}">Batal</a>
        </div>
    </form>
@endsection
