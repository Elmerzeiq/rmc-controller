@extends('layouts.app')
@section('title', 'Saldo Awal Stok')
@section('content')
    <x-page-header section="Transaksi Stok" title="Tambah saldo awal material" subtitle="Saldo nyata pada awal tanggal yang dipilih, sebelum transaksi pada hari itu.">
        <a class="btn btn-light" href="{{ route('stock-transactions.index') }}">Kembali</a>
    </x-page-header>
    @if ($materials->isNotEmpty())
        <form method="POST" action="{{ route('stock-transactions.opening.store') }}" class="card">
            @csrf
            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
            <div class="card-body">
                @php $options = $materials->mapWithKeys(fn ($material, $key) => [$key => $material['part_no_erp'] . ' · ' . ($material['unit'] ?? 'Tanpa UNIT') . ' · ' . ($material['part_name'] ?? '')])->all(); @endphp
                <x-form.select name="material_key" label="Material IMPORT / UNIT" :options="$options" required />
                <div class="row">
                    <div class="col-md-6"><x-form.input name="opening_date" label="Tanggal mulai pencatatan" type="date" :value="now()->format('Y-m-d')" :max="now()->format('Y-m-d')" help="Saldo berlaku pada awal tanggal ini. Untuk saldo awal bulan, pilih tanggal 1." required /></div>
                    <div class="col-md-6"><x-form.input name="opening_stock" label="Saldo awal" inputmode="decimal" placeholder="Isi 0 jika saldo nol" required /></div>
                </div>
                <x-form.input name="opening_reference" label="Referensi saldo awal" maxlength="100" placeholder="Nomor stock opname atau dokumen awal" />
                <label class="form-label" for="opening_notes">Keterangan</label>
                <textarea class="form-control" name="opening_notes" id="opening_notes" rows="3" maxlength="1000">{{ old('opening_notes') }}</textarea>
            </div>
            <div class="card-footer"><button class="btn btn-primary" type="submit">Simpan saldo awal</button></div>
        </form>
    @else
        <x-empty-state icon="boxes" title="Tidak ada material baru untuk saldo awal" message="Material IMPORT di BOM Master sudah mempunyai saldo awal atau belum tersedia. Buka kartu stok untuk mengubah saldo yang sudah ada." />
    @endif
@endsection
