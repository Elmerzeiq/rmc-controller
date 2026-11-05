@extends('layouts.app')
@section('title', 'Ubah Saldo Awal Stok')
@section('content')
    <x-page-header section="Transaksi Stok" title="Ubah saldo awal" :subtitle="$stockAccount->part_no_erp . ' · ' . ($stockAccount->unit ?? 'Tanpa UNIT')">
        <a class="btn btn-light" href="{{ route('stock-transactions.show', $stockAccount) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('stock-transactions.opening.update', $stockAccount) }}" class="card">
        @csrf @method('PUT')
        <input type="hidden" name="revision" value="{{ $stockAccount->revision }}" />
        <div class="card-body">
            <div class="row">
                <div class="col-md-6"><x-form.input name="opening_date" label="Tanggal mulai pencatatan" type="date" :value="$stockAccount->opening_date->format('Y-m-d')" :max="now()->format('Y-m-d')" required /></div>
                <div class="col-md-6"><x-form.input name="opening_stock" label="Saldo awal" :value="$stockAccount->opening_stock" inputmode="decimal" required /></div>
            </div>
            <x-form.input name="opening_reference" label="Referensi saldo awal" :value="$stockAccount->opening_reference" maxlength="100" />
            <label class="form-label" for="opening_notes">Keterangan</label>
            <textarea class="form-control" name="opening_notes" id="opening_notes" rows="3" maxlength="1000">{{ old('opening_notes', $stockAccount->opening_notes) }}</textarea>
            <div class="form-text mt-3">Perubahan saldo awal menghitung ulang seluruh saldo harian dan saldo aktual pada Calculation Import.</div>
        </div>
        <div class="card-footer"><button class="btn btn-primary" type="submit">Simpan perubahan</button></div>
    </form>
@endsection
