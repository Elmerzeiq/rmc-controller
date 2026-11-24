@extends('layouts.app')
@section('title', 'Edit DIV')
@section('content')
    <x-page-header :title="'Edit DIV'" section="Master data" subtitle="Isi nama DIV.">
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('divisions.index') : url()->previous(route('divisions.create')) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('divisions.update', $record->id) }}">
        @csrf
        @method('PUT')
        <x-card title="Data DIV">
            <x-form.input
                name="name"
                label="Nama DIV"
                :value="$record->name"
                maxlength="255"
                placeholder="Masukkan nama DIV"
                help="Nama otomatis menjadi huruf besar."
                data-uppercase
                required
            />
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan DIV</button>
            <a class="btn btn-light" href="{{ route('divisions.index') }}">Batal</a>
        </div>
    </form>
@endsection
