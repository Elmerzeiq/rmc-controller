@extends('layouts.app')
@section('title', 'Transaksi Stok IMPORT')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Stok material" title="Transaksi Stok IMPORT" subtitle="Saldo aktual dari saldo awal, penerimaan, dan pemakaian material.">
        <a class="btn btn-outline-primary" href="{{ route('import-stock.index', [...request()->except('page'), 'export' => 1]) }}"><i class="bi bi-download" aria-hidden="true"></i>Export Excel</a>
        <a class="btn btn-light" href="{{ route('import-stock.history') }}"><i class="bi bi-clock-history" aria-hidden="true"></i>Riwayat transaksi</a>
        @can('import.manage')
            <a class="btn btn-primary" href="{{ route('import-stock.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i>Tambah transaksi</a>
        @endcan
    </x-page-header>
    <div class="ci-overview mb-4">
        <div class="ci-overview-icon"><i class="bi bi-box-seam" aria-hidden="true"></i></div>
        <div>
            <div class="ci-eyebrow">SALDO AKTUAL · SOURCE IMPORT</div>
            <strong>Posisi stok {{ \Carbon\Carbon::parse($date)->translatedFormat('d F Y') }}</strong>
            <p>Saldo awal + barang masuk − barang keluar. Satu saldo untuk setiap PART NO ERP dan UNIT.</p>
        </div>
    </div>
    <div class="card mb-4">
        <form method="GET" action="{{ route('import-stock.index') }}" class="filter-bar border-0">
            <div><label class="form-label" for="date">Posisi sampai tanggal</label><input class="form-control" type="date" id="date" name="date" value="{{ $date }}" max="{{ now()->format('Y-m-d') }}" required /></div>
            <div class="filter-grow"><label class="form-label" for="q">Cari material</label><input class="form-control" id="q" name="q" value="{{ request('q') }}" placeholder="PART NO ERP, nama, atau UNIT" maxlength="255" /></div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('import-stock.index') }}">Reset</a>
        </form>
    </div>
    <div class="card">
        <div class="card-header">{{ $rows->total() }} material IMPORT</div>
        <x-table data-import-stock-balances>
            <thead><tr><th>PART NO ERP</th><th>PART NAME</th><th>UNIT</th><th>TANGGAL SALDO AWAL</th><th class="numeric">SALDO AWAL</th><th class="numeric text-success">MASUK</th><th class="numeric text-danger">KELUAR</th><th class="numeric">SALDO AKTUAL</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td class="code fw-semibold"><a href="{{ route('import-stock.history', ['q' => $row['part_no_erp']]) }}">{{ $row['part_no_erp'] }}</a></td>
                        <td class="wrap">{{ $row['part_name'] ?: '—' }}</td>
                        <td>{{ $row['unit'] ?? '—' }}</td>
                        <td>{{ $row['account']?->opening_date->format('d-m-Y') ?? 'Belum diisi' }}</td>
                        <td class="numeric">{{ $format($row['opening']) }}</td>
                        <td class="numeric text-success">{{ $format($row['incoming']) }}</td>
                        <td class="numeric text-danger">{{ $format($row['outgoing']) }}</td>
                        <td class="numeric"><span class="ci-level {{ $row['balance'] === null ? 'ci-level-empty' : 'ci-level-ok' }}">{{ $format($row['balance']) }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="p-0"><x-empty-state icon="box-seam" title="Material tidak ditemukan" message="Tambahkan material IMPORT pada BOM atau ubah pencarian." /></td></tr>
                @endforelse
            </tbody>
        </x-table>
        <x-pagination :records="$rows" />
    </div>
@endsection
