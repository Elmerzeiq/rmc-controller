@extends('layouts.app')
@section('title', 'Transaksi Stok Harian')
@section('content')
    <x-page-header section="Stok" title="Transaksi Stok Harian" subtitle="Saldo aktual material IMPORT per tanggal dan UNIT.">
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('stock-transactions.opening.create') }}">Tambah saldo awal</a>
            <a class="btn btn-primary" href="{{ route('stock-transactions.create') }}">Tambah transaksi</a>
        @endcan
        <a class="btn btn-light" href="{{ route('stock-transactions.index', [...$query, 'export' => 1]) }}">Export Excel</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" class="filter-bar border-0">
            <div><x-form.input name="from" label="Dari tanggal" type="date" :value="$from" :max="now()->format('Y-m-d')" required /></div>
            <div><x-form.input name="to" label="Sampai tanggal" type="date" :value="$to" :max="now()->format('Y-m-d')" required /></div>
            <div>
                <label class="form-label" for="account">Material / UNIT</label>
                <select class="form-select" name="account" id="account">
                    <option value="">Semua material</option>
                    @foreach ($accounts as $account)<option value="{{ $account->id }}" @selected(request('account') == $account->id)>{{ $account->part_no_erp }} · {{ $account->unit ?? 'Tanpa UNIT' }}</option>@endforeach
                </select>
            </div>
            <div class="filter-grow"><x-form.input name="q" label="Cari material" :value="request('q')" maxlength="255" placeholder="Part no ERP atau nama" /></div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
        </form>
    </div>
    <div class="panel-note mb-3">Saldo akhir = saldo awal + masuk − keluar + penyesuaian. Penyesuaian kurang tampil sebagai angka negatif. Hari tanpa transaksi tetap membawa saldo hari sebelumnya.</div>
    <div class="card">
        <x-table data-stock-daily-table>
            <thead><tr><th>Tanggal</th><th>PART NO ERP</th><th>PART NAME</th><th>UNIT</th><th class="numeric">Saldo awal</th><th class="numeric">Masuk</th><th class="numeric">Keluar</th><th class="numeric">Penyesuaian</th><th class="numeric">Saldo akhir</th><th>Rincian</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d-m-Y') }}</td>
                        <td class="code">{{ $row['account']->part_no_erp }}</td>
                        <td>{{ $row['account']->part_name ?? '—' }}</td>
                        <td>{{ $row['account']->unit ?? '—' }}</td>
                        @foreach (['opening', 'in', 'out', 'adjustment', 'closing'] as $field)<td class="numeric">@number($row[$field])</td>@endforeach
                        <td><a class="btn btn-sm btn-light" href="{{ route('stock-transactions.show', [$row['account'], 'from' => $row['date'], 'to' => $row['date']]) }}">Kartu stok</a></td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="p-0"><x-empty-state icon="arrow-left-right" title="Belum ada saldo stok pada rentang ini" message="Isi saldo awal material, lalu catat transaksi stok masuk, keluar, atau penyesuaian." /></td></tr>
                @endforelse
            </tbody>
        </x-table>
        @if ($rows->hasPages())<div class="card-footer">{{ $rows->links() }}</div>@endif
    </div>
@endsection
