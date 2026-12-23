@extends('layouts.app')
@section('title', 'Import '.$definition['label'].' A3')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="A3 Report" :title="'Import '.$definition['label']"
        :subtitle="$kind === 'beginning' ? 'Isi saldo awal material per gudang melalui Excel.' : ($kind === 'overuse' ? 'Atur batas overuse (%) per material dan bulan melalui Excel.' : 'Atur batas MIN dan MAX stok per material dan bulan melalui satu template Excel.')">
        <a class="btn btn-light" href="{{ route('a3-report.index', ['period' => $period?->id, 'source' => $source ?? '', 'warehouse' => $warehouseId]) }}">Kembali ke A3</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" action="{{ route('a3-report.stock-import.index', ['kind' => $kind]) }}" class="filter-bar border-0">
            <div>
                <label class="form-label" for="period">Bulan laporan</label>
                <select class="form-select" name="period" id="period" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                    @empty
                        <option value="">Belum ada bulan forecast</option>
                    @endforelse
                </select>
            </div>
            @if ($kind === 'beginning')
                <div>
                    @if (auth()->user()->isWarehouseUser())
                        <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" />
                        <label class="form-label">Gudang</label>
                        <input class="form-control" value="{{ $warehouses->firstWhere('id', $warehouseId)?->name }}" disabled />
                    @else
    @php($selectedWarehouseId = old('warehouse_id', $warehouseId))

    <label class="form-label" for="warehouse_id">
        Gudang <span class="text-danger">*</span>
    </label>
    <select
        class="form-select @error('warehouse_id') is-invalid @enderror"
        name="warehouse_id"
        id="warehouse_id"
        required
    >
        <option value="">Pilih…</option>
        @foreach ($warehouses as $warehouse)
            <option
                value="{{ $warehouse->id }}"
                @selected((string) $selectedWarehouseId === (string) $warehouse->id)
            >
                {{ $warehouse->code }} · {{ $warehouse->name }}
            </option>
        @endforeach
    </select>
    @error('warehouse_id')
        <div class="invalid-feedback">{{ $message }}</div>
    @enderror
@endif
                </div>
            @endif
            <button class="btn btn-primary" @disabled($periods->isEmpty())>Siapkan import</button>
        </form>
    </div>
    @if ($period)
        <div class="card mb-4" data-a3-stock-import-upload>
            <div class="card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
                <strong>{{ $definition['label'] }} · {{ $period->month->translatedFormat('F Y') }} · {{ $source ?? 'LOCAL & IMPORT' }}
                    @if ($kind === 'beginning') · {{ $warehouses->firstWhere('id', $warehouseId)?->name }} @endif
                </strong>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('a3-report.stock-import.template', ['kind' => $kind, 'period' => $period->id, 'source' => $source ?? '', 'warehouse_id' => $warehouseId]) }}">Download template</a>
            </div>
            <form method="POST" action="{{ route('a3-report.stock-import.preview', ['kind' => $kind]) }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="period" value="{{ $period->id }}" />
                @if ($kind === 'beginning')<input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" />@endif
                <div class="card-body">
                    <p>Download template, isi nilai {{ $kind === 'beginning' ? 'BEGINNING' : ($kind === 'overuse' ? 'OVERUSE (%)' : 'MIN dan MAX') }} untuk {{ $period->month->format('Y-m') }}, lalu upload untuk memeriksa perubahan.</p>
                    <x-form.input name="file" :label="'File Excel '.$definition['label']" type="file" accept=".xlsx,.xls" required
                        :help="$kind === 'overuse' ? 'Isi persentase 0 sampai 100000, maksimal 2 angka desimal. Satu baris per SOURCE, PART NO ERP, dan UNIT. Sel kosong dilewati; 0 sah.' : 'Isi SOURCE (LOCAL atau IMPORT) langsung di Excel. Satu baris per SOURCE, PART NO ERP, dan UNIT. Sel kosong dilewati; 0 sah. Nilai desimal dibulatkan ke bilangan terdekat saat import, maksimal 14 digit dan 6 angka di belakang koma tanpa pemisah ribuan.'" />
                    @if ($kind === 'beginning')
                        <p class="form-text mb-0 mt-3">Isi stok aktual sebelum transaksi bulan ini. Beginning yang mengikuti saldo bulan sebelumnya tidak dapat diimpor. Koreksi saldo awal dilakukan pada bulan sumbernya; saldo bulan berikutnya mengikuti otomatis. MIN, MAX, dan transaksi tetap tersimpan.</p>
                    @elseif ($kind === 'minimum')
                        <p class="form-text mb-0 mt-3">MIN dan MAX berlaku per material dan bulan untuk semua gudang. MIN tidak boleh melebihi MAX. Sel kosong tidak mengubah nilai tersimpan; nilai 0 tetap sah. Beginning dan transaksi tetap tersimpan.</p>
                    @else
                        <p class="form-text mb-0 mt-3">Batas overuse berlaku per material dan bulan. Sel kosong tidak mengubah nilai tersimpan; nilai 0 tetap sah. Akses import ini hanya untuk Admin.</p>
                    @endif
                    <p class="form-text mb-0">Material terkait bulan tertutup tidak dapat diubah.</p>
                </div>
                <div class="card-footer text-end"><button class="btn btn-primary">Upload &amp; preview</button></div>
            </form>
        </div>
    @else
        <x-alert type="info">Tambahkan bulan forecast melalui SO terlebih dahulu.</x-alert>
    @endif
    @if ($batch)
        <div class="card mb-4" data-a3-stock-import-preview>
            <div class="card-header d-flex justify-content-between gap-2 flex-wrap">
                <strong>{{ $batch->filename }}</strong>
                <span><x-status-badge :status="$batch->status" /> · {{ $batch->valid_rows }} valid / {{ $batch->failed_rows }} bermasalah / {{ $batch->summary['skipped_rows'] }} dilewati</span>
            </div>
            <div class="card-body">
                @if ($batch->summary['ignored_column_count'] ?? 0)
                    <x-alert type="warning">{{ $batch->summary['ignored_column_count'] }} kolom diabaikan.</x-alert>
                @endif
                @if ($batch->summary['errors'] ?? [])
                    <x-alert type="error"><ul class="mb-0">@foreach ($batch->summary['errors'] as $message)<li>{{ $message }}</li>@endforeach</ul></x-alert>
                @endif
                @if ($batch->status === 'committed')
                    <x-alert type="success">Import {{ $definition['label'] }} tersimpan. {{ $batch->summary['changed_rows'] ?? 0 }} material diperbarui.</x-alert>
                @elseif ($batch->status === 'invalid')
                    <x-alert type="warning">Perubahan belum disimpan. Perbaiki seluruh kesalahan lalu upload ulang.</x-alert>
                @else
                    <x-alert type="info">Periksa nilai lama dan baru sebelum konfirmasi. Preview berlaku 30 menit; perubahan data memerlukan upload ulang.</x-alert>
                @endif
                <a class="btn btn-light btn-sm" href="{{ route('a3-report.stock-import.source', ['kind' => $kind, 'batch' => $batch]) }}">Download file asli</a>
            </div>
            <x-table>
                <thead><tr><th>Baris</th><th>SOURCE</th><th>PART NO ERP</th><th>UNIT</th>@if ($kind === 'minimum')<th class="numeric">MIN lama</th><th class="numeric">MIN baru</th><th class="numeric">MAX lama</th><th class="numeric">MAX baru</th>@elseif ($kind === 'overuse')<th class="numeric">Overuse lama</th><th class="numeric">Overuse baru</th>@else<th class="numeric">Beginning lama</th><th class="numeric">Beginning baru</th>@endif<th>Validasi</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($values = $row->normalized_values)
                        <tr>
                            <td>{{ $row->line_number }}</td><td>{{ $values['source'] }}</td><td class="code">{{ $values['part_no_erp'] }}</td><td>{{ $values['unit'] ?? 'Tanpa UNIT' }}</td>
                            @if ($kind === 'minimum')
                                <td class="numeric">{{ $format($row->differences['minimum_before']) }}</td><td class="numeric">{{ $row->differences['minimum_after'] === null ? 'Tetap' : $format($row->differences['minimum_after']) }}</td>
                                <td class="numeric">{{ $format($row->differences['maximum_before']) }}</td><td class="numeric">{{ $row->differences['maximum_after'] === null ? 'Tetap' : $format($row->differences['maximum_after']) }}</td>
                            @elseif ($kind === 'overuse')
                                <td class="numeric">{{ $row->differences['before'] === null ? 'Default' : $row->differences['before'].'%' }}</td>
                                <td class="numeric">{{ $row->status === 'skipped' ? 'Tetap' : $row->differences['after'].'%' }}</td>
                            @else
                                <td class="numeric">{{ $format($row->differences['before']) }}</td><td class="numeric">{{ $row->status === 'skipped' ? 'Dilewati' : $format($row->differences['after']) }}</td>
                            @endif
                            <td>@forelse ($row->errors as $message)<div class="text-danger">{{ $message }}</div>@empty<span class="{{ $row->status === 'skipped' ? 'text-secondary' : 'text-success' }}">{{ $row->status === 'skipped' ? 'Sel kosong dilewati' : 'Valid' }}</span>@endforelse</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
            @if ($batch->status === 'preview' && ! $batch->failed_rows && ! ($batch->summary['errors'] ?? []))
                <form method="POST" action="{{ route('a3-report.stock-import.commit', ['kind' => $kind, 'batch' => $batch]) }}" class="card-footer">
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="confirmed" name="confirmed" value="1" required />
                        <label class="form-check-label" for="confirmed">Saya sudah memeriksa bulan, material, dan seluruh perubahan {{ $definition['label'] }}.</label>
                    </div>
                    <button class="btn btn-primary">Konfirmasi &amp; simpan import</button>
                </form>
            @endif
        </div>
    @endif
    @if ($history->isNotEmpty())
        <div class="card">
            <div class="card-header"><strong>Import {{ $definition['label'] }} saya</strong></div>
            <x-table>
                <thead><tr><th>File</th><th>Bulan</th><th>Status</th><th>Baris</th></tr></thead>
                <tbody>@foreach ($history as $item)<tr>
                    <td><a href="{{ route('a3-report.stock-import.show', ['kind' => $kind, 'batch' => $item]) }}">{{ $item->filename }}</a></td>
                    <td>{{ $item->base_month->format('M-Y') }}</td><td><x-status-badge :status="$item->status" /></td><td>{{ $item->total_rows }}</td>
                </tr>@endforeach</tbody>
            </x-table>
        </div>
    @endif
@endsection
