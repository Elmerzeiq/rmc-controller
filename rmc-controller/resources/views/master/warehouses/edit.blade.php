@extends('layouts.app')
@section('title', 'Edit gudang')
@section('content')
    <x-page-header :title="'Edit gudang · ' . $warehouse->code" section="Master data" subtitle="Perbarui identitas dan status gudang." />
    <form method="POST" action="{{ route('warehouses.update', $warehouse) }}">
        @csrf
        @method('PUT')
        <x-card title="Data gudang">
            <div class="row g-3">
                <div class="col-md-3">
                    <x-form.input name="code" label="Kode gudang" :value="$warehouse->code" maxlength="32" required />
                </div>
                <div class="col-md-4">
                    <x-form.input name="name" label="Nama gudang" :value="$warehouse->name" maxlength="100" required />
                </div>
                <div class="col-md-5">
                    <x-form.input name="address" label="Alamat" :value="$warehouse->address" maxlength="255" />
                </div>
                <div class="col-md-3">
                    <x-form.select name="is_active" label="Status" :options="[1 => 'Aktif', 0 => 'Nonaktif']"
                        :value="(int) $warehouse->is_active" :placeholder="null" required />
                </div>
            </div>
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan gudang</button>
            <a class="btn btn-light" href="{{ route('warehouses.index') }}">Batal</a>
        </div>
    </form>
@endsection
