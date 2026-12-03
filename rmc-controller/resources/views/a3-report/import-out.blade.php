@extends('layouts.app')
@section('title', 'Import Actual Out / Transfer A3')
@section('content')
    @php
        $format = [\App\Services\ImportCalculationFormula::class, 'format'];
        $formTransactionType = old('transaction_type', $transactionType);
        $batchTransactionType = $batch?->summary['transaction_type'] ?? 'actual_out';
    @endphp
    <x-page-header section="A3 Report" title="Import Actual Out / Transfer"
        subtitle="Pilih barang keluar atau transfer antar gudang, lalu upload Excel untuk preview.">
        <a class="btn btn-light" href="{{ route('a3-report.index', ['date_from' => $date, 'date_to' => $date, 'source' => $source ?? '', 'warehouse' => $warehouseId]) }}">Kembali ke A3</a>
        <a
            class="btn btn-outline-primary"
            href="{{ route('a3-report.out-import.template', ['transaction_type' => $formTransactionType]) }}"
            data-a3-out-template
            data-actual-out-url="{{ route('a3-report.out-import.template', ['transaction_type' => 'actual_out']) }}"
            data-transfer-url="{{ route('a3-report.out-import.template', ['transaction_type' => 'transfer']) }}"
        ><i class="bi bi-download" aria-hidden="true"></i>Download template</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="POST" action="{{ route('a3-report.out-import.preview') }}" enctype="multipart/form-data">
            @csrf
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <x-form.input name="date" label="Tanggal transaksi" type="date" :value="old('date', $date)" required help="Pilih hari kerja yang bukan hari libur A3." />
                    </div>
                    <div class="col-md-2">
                        <label class="form-label" for="source">SOURCE</label>
                        <select class="form-select" name="source" id="source">
                            <option value="" @selected(old('source', $source) === null || old('source', $source) === '')>LOCAL &amp; IMPORT</option>
                            @foreach (['LOCAL', 'IMPORT'] as $value)
                                <option value="{{ $value }}" @selected(old('source', $source) === $value)>{{ $value }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="transaction_type">Jenis transaksi</label>
                        <select class="form-select" name="transaction_type" id="transaction_type" data-a3-out-transaction>
                            <option value="actual_out" @selected($formTransactionType === 'actual_out')>Barang keluar</option>
                            <option value="transfer" @selected($formTransactionType === 'transfer')>Transfer gudang</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        @if (auth()->user()->isWarehouseUser())
                            <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" data-a3-out-origin />
                            <label class="form-label">Gudang asal</label>
                            <input class="form-control" value="{{ $warehouses->firstWhere('id', $warehouseId)?->code }} · {{ $warehouses->firstWhere('id', $warehouseId)?->name }}" disabled />
                        @else
                            <x-form.select name="warehouse_id" label="Gudang asal"
                                :options="$warehouses->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->code . ' · ' . $warehouse->name])->all()"
                                :value="old('warehouse_id', $warehouseId)" required data-a3-out-origin />
                        @endif
                    </div>
                    <div class="col-md-4" data-a3-out-transfer-fields @if ($formTransactionType !== 'transfer') hidden @endif>
                        <x-form.select name="to_warehouse_id" label="Gudang tujuan transfer"
                            :options="$destinationWarehouses->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->code . ' · ' . $warehouse->name])->all()"
                            :help="$destinationWarehouses->isEmpty()
                                ? 'Tidak ada gudang aktif lain sebagai tujuan transfer.'
                                : 'Pilih gudang aktif selain gudang asal.'"
                            :value="old('to_warehouse_id', $toWarehouseId)" :required="$formTransactionType === 'transfer'" />
                    </div>
                    <div class="col-md-8">
                        <x-form.input name="file" label="File Excel" type="file" accept=".xlsx,.xls" required />
                        <p
                            class="form-text"
                            data-a3-out-file-help
                            data-actual-out="Header: SOURCE, PART NO ERP, UNIT, QTY KELUAR."
                            data-transfer="Header: SOURCE, PART NO ERP, UNIT, QTY TRANSFER. REFERENSI dan KETERANGAN opsional."
                        >{{ $formTransactionType === 'transfer'
                            ? 'Header: SOURCE, PART NO ERP, UNIT, QTY TRANSFER. REFERENSI dan KETERANGAN opsional.'
                            : 'Header: SOURCE, PART NO ERP, UNIT, QTY KELUAR.' }}</p>
                    </div>
                </div>
                <p class="form-text mb-0" data-a3-out-mode-help="transfer" @if ($formTransactionType !== 'transfer') hidden @endif>
                    Setiap baris menambahkan transaksi transfer baru dari gudang asal ke gudang tujuan. Upload ulang file yang sama akan menambahkan transfer lagi. Pastikan Beginning gudang asal sudah tersedia di A3.
                </p>
                <p class="form-text mb-0" data-a3-out-mode-help="actual_out" @if ($formTransactionType === 'transfer') hidden @endif>
                    Qty merupakan total harian dan mengganti Actual Out yang sudah ada untuk material pada tanggal ini. Material yang tidak ada di file tetap tersimpan. Isi 0 untuk mengosongkan total. Pastikan Beginning sudah tersedia di A3.
                </p>
            </div>
            <div class="card-footer text-end">
                <button class="btn btn-primary" type="submit"><i class="bi bi-upload" aria-hidden="true"></i>Upload &amp; preview</button>
            </div>
        </form>
    </div>
    @if ($batch)
        <div class="card mb-4" data-a3-out-preview>
            <div class="card-header d-flex justify-content-between gap-2 flex-wrap">
                <strong>
                    {{ $batch->filename }} · {{ $batch->summary['date'] }} ·
                    {{ $batchTransactionType === 'transfer' ? 'Transfer' : 'Barang keluar' }}
                    · {{ $warehouses->firstWhere('id', $batch->summary['warehouse_id'])?->name }}
                    @if ($batchTransactionType === 'transfer')
                        ke {{ $warehouses->firstWhere('id', $batch->summary['to_warehouse_id'] ?? null)?->name }}
                    @endif
                </strong>
                <span><x-status-badge :status="$batch->status" /> · {{ $batch->valid_rows }} valid / {{ $batch->total_rows }} baris</span>
            </div>
            <div class="card-body">
                @if ($batch->summary['errors'] ?? [])
                    <x-alert type="error">
                        <ul class="mb-0">@foreach ($batch->summary['errors'] as $message)<li>{{ $message }}</li>@endforeach</ul>
                    </x-alert>
                @endif
                @if ($batch->status === 'committed')
                    @if ($batchTransactionType === 'transfer')
                        <x-alert type="success">Import sudah disimpan sebagai Transfer Out dari gudang asal dan Transfer In ke gudang tujuan.</x-alert>
                    @else
                        <x-alert type="success">Import sudah disimpan. Actual Out, saldo A3, dan Level Aktual Calculation Material mengikuti data ini.</x-alert>
                    @endif
                @elseif ($batch->status === 'invalid')
                    <x-alert type="warning">Belum ada transaksi yang disimpan. Perbaiki seluruh kesalahan, lalu upload ulang.</x-alert>
                @else
                    <x-alert type="info">Periksa nilai lama dan baru sebelum konfirmasi. Preview berlaku 30 menit; perubahan data A3 atau BOM memerlukan preview baru.</x-alert>
                @endif
                <a class="btn btn-light btn-sm" href="{{ route('a3-report.out-import.source', $batch) }}">Download file asli</a>
            </div>
            <x-table>
                <thead><tr>
                    <th>Baris</th><th>SOURCE</th><th>PART NO ERP</th><th>UNIT</th>
                    @if ($batchTransactionType === 'transfer')
                        <th class="numeric">Total transfer sebelumnya</th><th class="numeric">Qty transfer di file</th>
                        <th class="numeric">Total setelah import</th>
                    @else
                        <th class="numeric">Actual Out lama</th><th class="numeric">Total baru</th>
                    @endif
                    <th class="numeric">Saldo gudang asal setelah import</th><th>Validasi</th>
                </tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($values = $row->normalized_values)
                        <tr>
                            <td>{{ $row->line_number }}</td><td>{{ $values['source'] }}</td>
                            <td class="code">{{ $values['part_no_erp'] ?? '—' }}</td><td>{{ $values['unit'] ?? 'Tanpa UNIT' }}</td>
                            <td class="numeric">{{ $format($row->differences['before'] ?? null) }}</td>
                            @if ($batchTransactionType === 'transfer')
                                <td class="numeric">{{ $format($values['quantity'] ?? null) }}</td>
                            @endif
                            <td class="numeric">{{ $format($row->differences['after'] ?? null) }}</td>
                            <td class="numeric">{{ $format($row->differences['stock_after'] ?? null) }}</td>
                            <td>
                                @if ($batchTransactionType === 'transfer')
                                @if ($values['reference'] ?? null)<small class="d-block">Ref: {{ $values['reference'] }}</small>@endif
                                @if ($values['notes'] ?? null)<small class="d-block">{{ $values['notes'] }}</small>@endif
                                @endif
                                @forelse ($row->errors as $message)<div class="text-danger">{{ $message }}</div>@empty<span class="text-success">Valid</span>@endforelse</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
            @if ($batch->status === 'preview' && ! $batch->failed_rows && ! ($batch->summary['errors'] ?? []))
                <form method="POST" action="{{ route('a3-report.out-import.commit', $batch) }}" class="card-footer">
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirmed" value="1" id="confirmed" required />
                        <label class="form-check-label" for="confirmed">
                            Saya sudah memeriksa tanggal dan seluruh perubahan {{ $batchTransactionType === 'transfer' ? 'Transfer' : 'total Actual Out' }}.
                        </label>
                    </div>
                    <button class="btn btn-primary" type="submit">Konfirmasi &amp; simpan semua</button>
                </form>
            @endif
        </div>
    @endif
    @if ($history->isNotEmpty())
        <div class="card">
            <div class="card-header"><strong>Riwayat import transaksi saya</strong></div>
            <x-table>
                <thead><tr><th>Tanggal</th><th>Jenis</th><th>File</th><th>Status</th><th class="numeric">Baris</th></tr></thead>
                <tbody>@foreach ($history as $item)<tr>
                    <td>{{ $item->summary['date'] }}</td>
                    <td>{{ ($item->summary['transaction_type'] ?? 'actual_out') === 'transfer' ? 'Transfer' : 'Barang keluar' }}</td>
                    <td><a href="{{ route('a3-report.out-import.show', $item) }}">{{ $item->filename }}</a></td>
                    <td><x-status-badge :status="$item->status" /></td><td class="numeric">{{ $item->total_rows }}</td>
                </tr>@endforeach</tbody>
            </x-table>
        </div>
    @endif
@endsection
