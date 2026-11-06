@extends('layouts.app')
@section('title', 'Input transaksi IMPORT')
@section('content')
    <x-page-header section="Transaksi Stok IMPORT" title="Input transaksi IMPORT" subtitle="Catat saldo awal, barang masuk, atau barang keluar sesuai kejadian aktual.">
        <a class="btn btn-light" href="{{ route('import-stock.index') }}">Kembali</a>
    </x-page-header>
    @if ($materials->isEmpty())
        <x-alert type="info">Tambahkan material SOURCE IMPORT pada BOM sebelum mencatat transaksi.</x-alert>
    @else
        <form method="POST" action="{{ route('import-stock.store') }}" class="card" data-import-stock-form>
            @csrf
            <input type="hidden" name="revision" value="{{ $revision }}" />
            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
            <div class="ci-form-heading"><span class="ci-form-icon"><i class="bi bi-arrow-left-right" aria-hidden="true"></i></span><div><h2>Data transaksi</h2><p>Jumlah mengikuti UNIT material yang dipilih.</p></div></div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <x-form.input name="transaction_date" type="date" label="Tanggal" :value="now()->format('Y-m-d')" :max="now()->format('Y-m-d')" required />
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="type">Jenis transaksi <span class="text-danger">*</span></label>
                        <select class="form-select" id="type" name="type" required>
                            @foreach (['in' => 'Barang masuk', 'out' => 'Barang keluar', 'opening' => 'Saldo awal / koreksi saldo awal'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('type', 'in') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="material_key">PART NO ERP <span class="text-danger">*</span></label>
                        <select class="form-select" id="material_key" name="material_key" required>
                            <option value="">Pilih material IMPORT</option>
                            @foreach ($materials as $material)
                                <option value="{{ $material['material_key'] }}" @selected(old('material_key') === $material['material_key'])>{{ $material['part_no_erp'] }} · {{ $material['unit'] ?? 'Tanpa UNIT' }}{{ $material['part_name'] ? ' · '.$material['part_name'] : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4"><x-form.input name="quantity" label="Jumlah" inputmode="decimal" maxlength="21" placeholder="Contoh: 100 atau 2,5" required /></div>
                    <div class="col-md-12"><x-form.input name="reference" label="Nomor referensi" maxlength="100" placeholder="Nomor penerimaan, surat jalan, atau pemakaian" /></div>
                    <div class="col-md-12"><label class="form-label" for="notes">Keterangan</label><textarea class="form-control" name="notes" id="notes" rows="3" maxlength="2000">{{ old('notes') }}</textarea></div>
                </div>
                <div class="ci-form-note mt-3"><i class="bi bi-info-circle" aria-hidden="true"></i><span>Isi saldo awal sebelum transaksi pertama; isi 0 jika stok awal nol. Koreksi saldo awal menggantikan nilai awal yang tersimpan. Barang masuk/keluar harus lebih dari nol dan tidak boleh membuat saldo negatif, termasuk pada transaksi setelahnya.</span></div>
            </div>
            <div class="card-footer d-flex justify-content-end gap-2"><a class="btn btn-light" href="{{ route('import-stock.index') }}">Batal</a><button class="btn btn-primary" type="submit">Simpan transaksi</button></div>
        </form>
    @endif
@endsection
