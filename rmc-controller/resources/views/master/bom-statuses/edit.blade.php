@extends('layouts.app')
@section('title', 'Edit Status BOM')
@section('content')
    <x-page-header :title="'Edit Status BOM'" section="Master data" subtitle="Isi nama Status BOM.">
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('bom-statuses.index') : url()->previous(route('bom-statuses.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('bom-statuses.update', $record->id) }}">
        @csrf
        @method('PUT')
        <x-card title="Data Status BOM">
            <x-form.input
                name="name"
                label="Nama Status BOM"
                :value="$record->name"
                maxlength="255"
                placeholder="Masukkan nama Status BOM"
                help="Nama otomatis menjadi huruf besar."
                data-uppercase
                required
            />
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan Status BOM</button>
            <a class="btn btn-light" href="{{ route('bom-statuses.index') }}">Batal</a>
        </div>
    </form>
@endsection
