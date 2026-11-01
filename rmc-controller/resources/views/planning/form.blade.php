@extends('layouts.app')
@section('title', $cycle->exists ? 'Edit siklus' : 'Buat siklus')
@section('content')
    <x-page-header
        :title="$cycle->exists ? 'Edit planning cycle' : 'Buat planning cycle'"
        subtitle="Daftar periode dibuat dari rentang yang Anda pilih, termasuk saat melewati pergantian tahun."
    />
    <form method="POST" action="{{ $cycle->exists ? route('cycles.update', $cycle) : route('cycles.store') }}">
        @csrf
        @if ($cycle->exists)
            @method('PUT')
        @endif
        <div class="row g-4">
            <div class="col-lg-7">
                <x-card title="Informasi siklus">
                    <x-form.input
                        name="name"
                        label="Nama planning cycle"
                        :value="$cycle->name"
                        required
                        maxlength="255"
                    />
                    @if (!$cycle->exists)
                        <div class="row">
                            <div class="col-md-6">
                                <x-form.month-picker name="base_month" label="Base Month / bulan awal" />
                            </div>
                            <div class="col-md-6"><x-form.month-picker name="end_month" label="Bulan akhir" /></div>
                        </div>
                    @else
                        <div class="panel-note mb-3">
                            {{ $cycle->base_month->format('M Y') }} — {{ $cycle->end_month->format('M Y') }}. Periode
                            diperpanjang melalui import lanjut secara berurutan.
                        </div>
                    @endif
                    <x-form.select
                        name="is_active"
                        label="Status siklus"
                        :value="$cycle->exists ? (int) $cycle->is_active : 1"
                        :options="[1 => 'Aktif', 0 => 'Nonaktif']"
                        :placeholder="null"
                        required
                    />
                    <button class="btn btn-primary" type="submit">Simpan siklus</button>
                    <a class="btn btn-light" href="{{ route('cycles.index') }}">Batal</a>
                </x-card>
            </div>
            <div class="col-lg-5">
                <div class="panel-note">
                    Siklus mengelompokkan SO dan periode forecast. Master BOM yang sama digunakan untuk menghitung
                    kebutuhan material di seluruh siklus.
                </div>
            </div>
        </div>
    </form>
@endsection
