@extends('layouts.app')
@section('title', 'Import Actual Receipt A3')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="A3 Report" title="Import Actual Receipt" subtitle="Import penerimaan aktual banyak material untuk satu tanggal.">
        <a class="btn btn-light" href="{{ route('a3-report.index', ['date_from' => $date, 'date_to' => $date, 'warehouse' => $warehouseId]) }}">Kembali ke A3</a>
        <a class="btn btn-outline-primary" href="{{ route('a3-report.actual-receipt-import.template') }}"><i class="bi bi-download" aria-hidden="true"></i>Download template</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="POST" action="{{ route('a3-report.actual-receipt-import.preview') }}" enctype="multipart/form-data">
            @csrf
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-3">
                        <x-form.input name="date" label="Tanggal penerimaan" type="date" :value="old('date', $date)" required help="Sabtu/Minggu diperbolehkan dan tetap dihitung libur. Hari libur tambahan A3 tidak dapat dipilih." />
                    </div>
                    <div class="col-md-3">
                        @if (auth()->user()->isWarehouseUser())
                            <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" />
                            <label class="form-label">Gudang</label>
                            <input class="form-control" value="{{ $warehouses->firstWhere('id', $warehouseId)?->code }} · {{ $warehouses->firstWhere('id', $warehouseId)?->name }}" disabled />
                        @else
                            <x-form.select name="warehouse_id" label="Gudang"
                                :options="$warehouses->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->code . ' · ' . $warehouse->name])->all()"
                                :value="$warehouseId" required />
                        @endif
                    </div>
                    <div class="col-md-6">
                        <x-form.input name="file" label="File Excel" type="file" accept=".xlsx,.xls" required help="Header wajib: PART NO ERP, UNIT, QTY ACTUAL RECEIPT, NO INVOICE. SOURCE dan KETERANGAN opsional. Nilai desimal hingga 6 angka di belakang koma dibulatkan ke bilangan terdekat saat import." />
                    </div>
                </div>
                <p class="form-text mb-0">SOURCE dideteksi dari PART NO ERP dan UNIT; isi SOURCE jika terdapat lebih dari satu kecocokan. Import hanya membuat Actual Receipt baru. Material, tanggal, dan gudang yang sudah memiliki Actual Receipt ditolak. NO INVOICE dan material yang sudah tercatat juga ditolak. Gabungkan total harian setiap material menjadi satu baris.</p>
            </div>
            <div class="card-footer text-end">
                <button class="btn btn-primary" type="submit"><i class="bi bi-upload" aria-hidden="true"></i>Upload &amp; preview</button>
            </div>
        </form>
    </div>
    @if ($batch)
        <div class="card mb-4" data-a3-actual-receipt-preview>
            <div class="card-header d-flex justify-content-between gap-2 flex-wrap">
                <strong>{{ $batch->filename }} · {{ $batch->summary['date'] }}</strong>
                <span><x-status-badge :status="$batch->status" /> · {{ $batch->valid_rows }} valid / {{ $batch->total_rows }} baris</span>
            </div>
            <div class="card-body">
                @if ($batch->summary['ignored_column_count'] ?? 0)
                    <x-alert type="warning">{{ $batch->summary['ignored_column_count'] }} kolom diabaikan.</x-alert>
                @endif
                @if ($batch->summary['errors'] ?? [])
                    <x-alert type="error">
                        <ul class="mb-0">@foreach ($batch->summary['errors'] as $message)<li>{{ $message }}</li>@endforeach</ul>
                    </x-alert>
                @endif
                @if ($batch->status === 'committed')
                    <x-alert type="success">Import sudah disimpan. Actual Receipt, Outstanding Receipt, dan On Hand Stock mengikuti data ini.</x-alert>
                @elseif ($batch->status === 'invalid')
                    <x-alert type="warning">Belum ada transaksi yang disimpan. Perbaiki seluruh kesalahan, lalu upload ulang.</x-alert>
                @else
                    <x-alert type="info">Periksa tanggal, material, serta nilai lama dan baru sebelum konfirmasi. Preview berlaku 30 menit; perubahan data A3 atau BOM memerlukan preview baru.</x-alert>
                @endif
                <a class="btn btn-light btn-sm" href="{{ route('a3-report.actual-receipt-import.source', $batch) }}">Download file asli</a>
            </div>
            <x-table>
                <thead><tr>
                    <th>Baris</th><th>SOURCE</th><th>PART NO ERP</th><th>UNIT</th><th>Tanggal sebelumnya</th>
                    <th class="numeric">Actual Receipt lama</th><th class="numeric">Qty baru</th><th>Validasi</th>
                </tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($values = $row->normalized_values)
                        <tr>
                            <td>{{ $row->line_number }}</td><td>{{ $values['source'] ?? '—' }}</td>
                            <td class="code">{{ $values['part_no_erp'] ?? '—' }}</td><td>{{ $values['unit'] ?? 'Tanpa UNIT' }}</td>
                            <td>{{ $row->differences['from_date'] ?? '—' }}</td>
                            <td class="numeric">{{ $format($row->differences['before'] ?? null) }}</td>
                            <td class="numeric">{{ $format($row->differences['after'] ?? null) }}</td>
                            <td>
                                @if ($values['reference'] ?? null)<small class="d-block">No Invoice: {{ $values['reference'] }}</small>@endif
                                @if ($values['notes'] ?? null)<small class="d-block">{{ $values['notes'] }}</small>@endif
                                @forelse ($row->errors as $message)<div class="text-danger">{{ $message }}</div>@empty<span class="text-success">Valid</span>@endforelse
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
            @if ($batch->status === 'preview' && ! $batch->failed_rows && ! ($batch->summary['errors'] ?? []))
                <form method="POST" action="{{ route('a3-report.actual-receipt-import.commit', $batch) }}" class="card-footer">
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirmed" value="1" id="confirmed" required />
                        <label class="form-check-label" for="confirmed">Saya sudah memeriksa tanggal dan seluruh perubahan Actual Receipt.</label>
                    </div>
                    <button class="btn btn-primary" type="submit">Konfirmasi &amp; simpan semua</button>
                </form>
            @endif
        </div>
    @endif
    @if ($history->isNotEmpty())
        <div class="card">
            <div class="card-header"><strong>Riwayat import Actual Receipt saya</strong></div>
            <x-table>
                <thead><tr><th>Tanggal</th><th>File</th><th>Status</th><th class="numeric">Baris</th></tr></thead>
                <tbody>@foreach ($history as $item)<tr>
                    <td>{{ $item->summary['date'] }}</td><td><a href="{{ route('a3-report.actual-receipt-import.show', $item) }}">{{ $item->filename }}</a></td>
                    <td><x-status-badge :status="$item->status" /></td><td class="numeric">{{ $item->total_rows }}</td>
                </tr>@endforeach</tbody>
            </x-table>
        </div>
    @endif
@endsection
