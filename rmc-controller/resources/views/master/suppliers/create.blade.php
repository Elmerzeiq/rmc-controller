@extends('layouts.app')
@section('title', 'Tambah Supplier')
@section('content')
    <x-page-header :title="'Tambah Supplier'" section="Master data" subtitle="Isi nama Supplier.">
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('suppliers.index') : url()->previous(route('suppliers.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('suppliers.store') }}">
        @csrf
        <x-card title="Data Supplier">
            <x-form.input
                name="name"
                label="Nama Supplier"
                :value="$record->name"
                maxlength="255"
                placeholder="Masukkan nama Supplier"
                help="Nama otomatis menjadi huruf besar."
                data-uppercase
                required
            />
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan Supplier</button>
            <a class="btn btn-light" href="{{ route('suppliers.index') }}">Batal</a>
        </div>
    </form>
@endsection
