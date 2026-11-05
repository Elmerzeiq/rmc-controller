@extends('layouts.app')
@section('title', 'Edit Transaksi Stok')
@section('content')
    <x-page-header section="Transaksi Stok" title="Edit transaksi harian" :subtitle="$account->part_no_erp . ' · ' . ($account->unit ?? 'Tanpa UNIT')">
        <a class="btn btn-light" href="{{ route('stock-transactions.show', [$account, 'from' => $stockMovement->transaction_date->format('Y-m-d'), 'to' => $stockMovement->transaction_date->format('Y-m-d')]) }}">Kembali</a>
    </x-page-header>
    <form method="POST" action="{{ route('stock-transactions.update', $stockMovement) }}" class="card">
        @csrf @method('PUT')
        <input type="hidden" name="revision" value="{{ $account->revision }}" />
        <div class="card-body">
            <div class="row">
                <div class="col-md-4"><x-form.input name="transaction_date" label="Tanggal transaksi" type="date" :value="$stockMovement->transaction_date->format('Y-m-d')" :min="$account->opening_date->format('Y-m-d')" :max="now()->format('Y-m-d')" required /></div>
                <div class="col-md-4"><x-form.select name="type" label="Jenis transaksi" :options="\App\Models\StockMovement::TYPES" :value="$stockMovement->type" :placeholder="null" required /></div>
                <div class="col-md-4"><x-form.input name="quantity" :label="'Jumlah (' . ($account->unit ?? 'UNIT material') . ')'" :value="$stockMovement->quantity" inputmode="decimal" required /></div>
            </div>
            <x-form.input name="reference" label="Nomor referensi" :value="$stockMovement->reference" maxlength="100" />
            <label class="form-label" for="notes">Keterangan (wajib untuk penyesuaian)</label>
            <textarea class="form-control" name="notes" id="notes" rows="3" maxlength="1000">{{ old('notes', $stockMovement->notes) }}</textarea>
        </div>
        <div class="card-footer"><button class="btn btn-primary" type="submit">Simpan perubahan</button></div>
    </form>
@endsection
