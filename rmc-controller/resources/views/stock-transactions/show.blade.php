@extends('layouts.app')
@section('title', 'Kartu Stok')
@section('content')
    <x-page-header section="Transaksi Stok" title="Kartu Stok" :subtitle="$stockAccount->part_no_erp . ' · ' . ($stockAccount->unit ?? 'Tanpa UNIT')">
        <a class="btn btn-light" href="{{ route('stock-transactions.index', $query) }}">Kembali</a>
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('stock-transactions.opening.edit', $stockAccount) }}">Ubah saldo awal</a>
            <a class="btn btn-primary" href="{{ route('stock-transactions.create', ['account' => $stockAccount->id, 'date' => $to]) }}">Tambah transaksi</a>
        @endcan
        <a class="btn btn-light" href="{{ route('stock-transactions.show', [$stockAccount, ...$query, 'export' => 1]) }}">Export Excel</a>
    </x-page-header>
    <div class="card mb-3">
        <form method="GET" class="filter-bar border-0">
            <div><x-form.input name="from" label="Dari tanggal" type="date" :value="$from" :max="now()->format('Y-m-d')" required /></div>
            <div><x-form.input name="to" label="Sampai tanggal" type="date" :value="$to" :max="now()->format('Y-m-d')" required /></div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
        </form>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-md-6"><x-card title="Saldo awal rentang"><span class="h4">@number($daily->first()['opening'] ?? null)</span> {{ $stockAccount->unit }}</x-card></div>
        <div class="col-md-6"><x-card title="Saldo akhir rentang"><span class="h4">@number($daily->last()['closing'] ?? null)</span> {{ $stockAccount->unit }}</x-card></div>
    </div>
    <div class="card">
        <x-table data-stock-ledger-table>
            <thead><tr><th>Tanggal</th><th>Jenis</th><th class="numeric">Jumlah</th><th class="numeric">Saldo sebelum</th><th class="numeric">Saldo sesudah</th><th>Referensi</th><th>Keterangan</th><th>Dicatat oleh</th>@can('import.manage')<th>Aksi</th>@endcan</tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d-m-Y') }}</td>
                        <td>{{ $row['type'] }}</td>
                        <td class="numeric">@number($row['quantity'])</td>
                        <td class="numeric">@number($row['before'])</td>
                        <td class="numeric">@number($row['after'])</td>
                        <td>{{ $row['reference'] ?? '—' }}</td>
                        <td class="wrap">{{ $row['notes'] ?? '—' }}</td>
                        <td>{{ $row['movement']?->user?->name ?? '—' }}</td>
                        @can('import.manage')
                            <td>
                                @if ($row['movement'])
                                    <div class="d-flex gap-2">
                                        <a class="btn btn-sm btn-light" href="{{ route('stock-transactions.edit', $row['movement']) }}">Edit</a>
                                        @can('admin')
                                            <form method="POST" action="{{ route('stock-transactions.destroy', $row['movement']) }}" data-confirm="Hapus transaksi {{ $row['type'] }} tanggal {{ $row['date'] }}? Saldo akan dihitung ulang.">
                                                @csrf @method('DELETE')
                                                <input type="hidden" name="revision" value="{{ $stockAccount->revision }}" />
                                                <input type="hidden" name="confirmed" value="1" />
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Hapus</button>
                                            </form>
                                        @endcan
                                    </div>
                                @else
                                    <a class="btn btn-sm btn-light" href="{{ route('stock-transactions.opening.edit', $stockAccount) }}">Ubah saldo awal</a>
                                @endif
                            </td>
                        @endcan
                    </tr>
                @empty
                    <tr><td colspan="{{ auth()->user()->can('import.manage') ? 9 : 8 }}" class="p-0"><x-empty-state icon="journal-text" title="Belum ada transaksi pada rentang ini" message="Saldo dibawa dari transaksi sebelumnya. Ubah rentang tanggal untuk melihat riwayat lainnya." /></td></tr>
                @endforelse
            </tbody>
        </x-table>
        @if ($rows->hasPages())<div class="card-footer">{{ $rows->links() }}</div>@endif
    </div>
@endsection
