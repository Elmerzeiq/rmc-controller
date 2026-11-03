@extends('layouts.app')
@section('title', $unit->exists ? 'Edit unit' : 'Tambah unit')
@section('content')
    <x-page-header
        :title="$unit->exists ? 'Edit unit' : 'Tambah unit'"
        section="Master data"
        subtitle="Daftarkan satuan untuk material pada BOM Master."
    >
        <a class="btn btn-light" href="{{ route('units.index') }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ $unit->exists ? route('units.update', $unit) : route('units.store') }}">
        @csrf
        @if ($unit->exists)
            @method('PUT')
        @endif
        <x-card title="Data unit">
            <div class="row g-3">
                <div class="col-md-4">
                    <x-form.input
                        name="code"
                        label="Kode unit"
                        :value="$unit->code"
                        placeholder="Contoh: PCS, KG, M"
                        maxlength="32"
                        required
                    />
                    <p class="form-text">Huruf, angka, titik, tanda hubung, atau garis bawah. Kode disimpan dalam huruf besar.</p>
                </div>
                <div class="col-md-4">
                    <x-form.input name="name" label="Nama unit" :value="$unit->name" maxlength="100" required />
                </div>
                <div class="col-md-4">
                    <x-form.select
                        name="is_active"
                        label="Status"
                        :options="[1 => 'Aktif', 0 => 'Nonaktif']"
                        :value="(int) $unit->is_active"
                        :placeholder="null"
                        required
                    />
                </div>
            </div>
            <p class="small text-secondary mb-0">
                Unit aktif tersedia pada form dan import BOM. Kode yang sudah dipakai BOM atau riwayatnya
                tidak dapat diganti atau dihapus.
            </p>
        </x-card>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Simpan unit</button>
            <a class="btn btn-light" href="{{ route('units.index') }}">Batal</a>
        </div>
    </form>
@endsection
