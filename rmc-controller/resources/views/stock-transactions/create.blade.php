@extends('layouts.app')
@section('title', 'Tambah Transaksi Stok')
@section('content')
    <x-page-header section="Transaksi Stok" title="Tambah transaksi harian" subtitle="Catat penerimaan, pemakaian, atau penyesuaian saldo material.">
        <a class="btn btn-light" href="{{ route('stock-transactions.index') }}">Kembali</a>
    </x-page-header>
    @if ($account)
        <div class="card mb-3">
            <form method="GET" class="filter-bar border-0" action="{{ route('stock-transactions.create') }}">
                <div class="filter-grow">
                    <label class="form-label" for="account">Material / UNIT</label>
                    <select class="form-select" name="account" id="account">
                        @foreach ($accounts as $option)<option value="{{ $option->id }}" @selected($account->id === $option->id)>{{ $option->part_no_erp }} · {{ $option->unit ?? 'Tanpa UNIT' }} · {{ $option->part_name }}</option>@endforeach
                    </select>
                </div>
                <input type="hidden" name="date" value="{{ $date }}" />
                <button class="btn btn-light" type="submit">Pilih material</button>
            </form>
        </div>
        <div class="panel-note mb-3"><strong>{{ $account->part_no_erp }} · {{ $account->unit ?? 'Tanpa UNIT' }}</strong> · Saldo hari ini: @number($balance). Penyesuaian diisi sebesar jumlah penambahan atau pengurangan saldo.</div>
        <form method="POST" action="{{ route('stock-transactions.store') }}" class="card">
            @csrf
            <input type="hidden" name="stock_account_id" value="{{ $account->id }}" />
            <input type="hidden" name="revision" value="{{ $account->revision }}" />
            <input type="hidden" name="entry_key" value="{{ old('entry_key', $entryKey) }}" />
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4"><x-form.input name="transaction_date" label="Tanggal transaksi" type="date" :value="$date" :min="$account->opening_date->format('Y-m-d')" :max="now()->format('Y-m-d')" required /></div>
                    <div class="col-md-4"><x-form.select name="type" label="Jenis transaksi" :options="\App\Models\StockMovement::TYPES" value="IN" :placeholder="null" required /></div>
                    <div class="col-md-4"><x-form.input name="quantity" :label="'Jumlah (' . ($account->unit ?? 'UNIT material') . ')'" inputmode="decimal" required /></div>
                </div>
                <x-form.input name="reference" label="Nomor referensi" maxlength="100" placeholder="Surat jalan, penerimaan, atau bukti pemakaian" />
                <label class="form-label" for="notes">Keterangan (wajib untuk penyesuaian)</label>
                <textarea class="form-control" name="notes" id="notes" rows="3" maxlength="1000">{{ old('notes') }}</textarea>
            </div>
            <div class="card-footer"><button class="btn btn-primary" type="submit">Simpan transaksi</button></div>
        </form>
    @else
        <x-empty-state icon="boxes" title="Saldo awal belum tersedia" message="Isi saldo awal material terlebih dahulu sebelum mencatat transaksi harian." />
        <a class="btn btn-primary mt-3" href="{{ route('stock-transactions.opening.create') }}">Tambah saldo awal</a>
    @endif
@endsection
