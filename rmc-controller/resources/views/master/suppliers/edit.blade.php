@extends('layouts.app')
@section('title', 'Edit Supplier')
@section('content')
    <x-page-header :title="'Edit Supplier'" section="Master data" subtitle="Isi nama Supplier.">
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('suppliers.index') : url()->previous(route('suppliers.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('suppliers.update', $record->id) }}">
        @csrf
        @method('PUT')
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
