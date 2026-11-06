@extends('layouts.app')
@section('title', 'Riwayat transaksi IMPORT')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Transaksi Stok IMPORT" title="Riwayat transaksi IMPORT" subtitle="Riwayat barang masuk dan keluar. Transaksi yang dibatalkan tetap tersimpan.">
        <a class="btn btn-light" href="{{ route('import-stock.index') }}">Saldo stok</a>
        @can('import.manage')<a class="btn btn-primary" href="{{ route('import-stock.create') }}">Tambah transaksi</a>@endcan
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" action="{{ route('import-stock.history') }}" class="filter-bar border-0">
            <div><label class="form-label" for="from">Dari tanggal</label><input class="form-control" type="date" id="from" name="from" value="{{ request('from') }}" /></div>
            <div><label class="form-label" for="to">Sampai tanggal</label><input class="form-control" type="date" id="to" name="to" value="{{ request('to') }}" /></div>
            <div><label class="form-label" for="type">Jenis</label><select class="form-select" id="type" name="type"><option value="">Semua</option><option value="in" @selected(request('type') === 'in')>Barang masuk</option><option value="out" @selected(request('type') === 'out')>Barang keluar</option></select></div>
            <div class="filter-grow"><label class="form-label" for="q">PART NO ERP</label><input class="form-control" name="q" id="q" value="{{ request('q') }}" maxlength="255" /></div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('import-stock.history') }}">Reset</a>
        </form>
    </div>
    <div class="card">
        <div class="card-header">{{ $movements->total() }} transaksi</div>
        <x-table data-import-stock-history>
            <thead><tr><th>TANGGAL</th><th>PART NO ERP</th><th>UNIT</th><th>JENIS</th><th class="numeric">JUMLAH</th><th>REFERENSI</th><th>KETERANGAN</th><th>STATUS</th>@can('import.manage')<th>AKSI</th>@endcan</tr></thead>
            <tbody>
                @forelse ($movements as $movement)
                    <tr>
                        <td>{{ $movement->transaction_date->format('d-m-Y') }}</td>
                        <td class="code">{{ $movement->account->part_no_erp }}</td>
                        <td>{{ $movement->account->unit ?? '—' }}</td>
                        <td><span class="ci-level {{ $movement->type === 'in' ? 'ci-level-ok' : 'ci-level-low' }}">{{ $movement->type === 'in' ? 'Masuk' : 'Keluar' }}</span></td>
                        <td class="numeric fw-semibold">{{ $format($movement->quantity) }}</td>
                        <td>{{ $movement->reference ?: '—' }}</td>
                        <td class="wrap">{{ $movement->notes ?: '—' }}</td>
                        <td>
                            @if ($movement->cancelled_at)
                                <span class="text-secondary">Dibatalkan</span><small class="d-block text-secondary">{{ $movement->cancellation_reason }}</small>
                            @else
                                <span class="text-success">Aktif</span>
                            @endif
                        </td>
                        @can('import.manage')
                            <td>
                                @if (! $movement->cancelled_at)
                                    <details>
                                        <summary class="text-danger">Batalkan</summary>
                                        <form method="POST" action="{{ route('import-stock.cancel', $movement->id) }}" class="mt-2" data-confirm="Batalkan transaksi ini dan hitung ulang saldo stok?">
                                            @csrf
                                            <input type="hidden" name="revision" value="{{ $revision }}" />
                                            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
                                            <label class="form-label" for="reason_{{ $movement->id }}">Alasan pembatalan</label>
                                            <input class="form-control form-control-sm mb-2" id="reason_{{ $movement->id }}" name="cancellation_reason" maxlength="255" required />
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Konfirmasi batal</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        @endcan
                    </tr>
                @empty
                    <tr><td colspan="{{ auth()->user()->can('import.manage') ? 9 : 8 }}" class="p-0"><x-empty-state icon="clock-history" title="Belum ada transaksi" message="Catat barang masuk atau barang keluar untuk melihat riwayatnya." /></td></tr>
                @endforelse
            </tbody>
        </x-table>
        <x-pagination :records="$movements" />
    </div>
@endsection
