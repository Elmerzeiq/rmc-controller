@extends('layouts.app')
@section('title', 'Stok awal Calculation Import')
@section('content')
    <x-page-header section="Calculation Import" title="Input stok awal" :subtitle="$row['part_no_erp'] . ' · ' . ($row['unit'] ?? 'Tanpa UNIT')">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp']]) }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">
        <strong>{{ $period->month->translatedFormat('F Y') }}</strong>
        <div>Isi end stock {{ $period->month->copy()->subMonth()->translatedFormat('F Y') }} sebagai stok awal perhitungan. Isi 0 jika stok memang nol.</div>
        <div>Forecast bulan ini: @number($row['forecast']) · Forecast bulan berikutnya: @number($row['next_forecast'])</div>
    </div>
    @if ($row['opening_auto'])
        @if ($row['opening_source'] === 'actual')
            <x-alert type="info">Stok awal @number($row['opening_stock']) berasal dari saldo aktual transaksi sebelum {{ $period->month->format('d-m-Y') }}.</x-alert>
            <a class="btn btn-light" href="{{ route('stock-transactions.index', ['q' => $row['part_no_erp']]) }}">Buka transaksi stok</a>
        @else
            <x-alert type="info">Stok awal @number($row['opening_stock']) diambil otomatis dari proyeksi end stock bulan sebelumnya. Ubah input pada bulan sumber untuk memperbarui perhitungan.</x-alert>
        @endif
    @else
        <form method="POST" action="{{ route('calculation-import.store') }}" class="card">
            @csrf
            <input type="hidden" name="period" value="{{ $period->id }}" />
            <input type="hidden" name="material_key" value="{{ $row['material_key'] }}" />
            <input type="hidden" name="revision" value="{{ $state->revision }}" />
            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
            <div class="card-body">
                <x-form.input name="opening_stock" :label="'End stock ' . $period->month->copy()->subMonth()->translatedFormat('F Y')" :value="$row['manual_opening']" inputmode="decimal" placeholder="Belum diisi" help="Gunakan koma atau titik untuk desimal, tanpa pemisah ribuan. Kosongkan untuk menghapus nilai awal manual." />
            </div>
            <div class="card-footer d-flex gap-2">
                <button class="btn btn-primary" type="submit">Simpan &amp; hitung</button>
                <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id]) }}">Batal</a>
            </div>
        </form>
    @endif
@endsection
