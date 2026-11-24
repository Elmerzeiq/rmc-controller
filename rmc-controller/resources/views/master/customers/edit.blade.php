@extends('layouts.app')
@section('title', 'Edit Customer')
@section('content')
    <x-page-header :title="'Edit Customer'" section="Master data" subtitle="Isi nama Customer.">
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('customers.index') : url()->previous(route('customers.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('customers.update', $record->id) }}">
        @csrf
        @method('PUT')
        <x-card title="Data Customer">
            <x-form.input
                name="name"
                label="Nama Customer"
                :value="$record->name"
                maxlength="255"
                placeholder="Masukkan nama Customer"
                help="Nama otomatis menjadi huruf besar."
                data-uppercase
                required
            />
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan Customer</button>
            <a class="btn btn-light" href="{{ route('customers.index') }}">Batal</a>
        </div>
    </form>
@endsection
