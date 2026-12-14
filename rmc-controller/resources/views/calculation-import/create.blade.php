@extends('layouts.app')
@section('title', 'Import level stok')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Calculation Material" title="Import level stok" subtitle="Import target berbeda per material untuk satu atau beberapa bulan melalui Excel.">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period?->id, 'source' => $source ?? '']) }}">Kembali ke perhitungan</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" action="{{ route('calculation-import.create') }}" class="filter-bar border-0">
            <div>
                <label class="form-label" for="period">Bulan awal</label>
                <select class="form-select" id="period" name="period" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                    @empty
                        <option value="">Belum ada bulan forecast</option>
                    @endforelse
                </select>
            </div>
            <div>
                <label class="form-label" for="through">Bulan akhir</label>
                <select class="form-select" id="through" name="through" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($through?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                    @empty
                        <option value="">Belum ada bulan forecast</option>
                    @endforelse
                </select>
            </div>
            <div>
                <label class="form-label" for="source">SOURCE</label>
                <select class="form-select" name="source" id="source">
                    <option value="" @selected($source === null)>LOCAL &amp; IMPORT</option>
                    @foreach (['LOCAL', 'IMPORT'] as $value)
                        <option value="{{ $value }}" @selected($source === $value)>{{ $value }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-primary" type="submit" @disabled($periods->isEmpty())>Siapkan import</button>
        </form>
    </div>
    @if ($period && $through)
        <div class="card mb-4" data-level-import-upload>
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <strong>{{ $period->month->translatedFormat('F Y') }} – {{ $through->month->translatedFormat('F Y') }} · {{ $source ?? 'LOCAL & IMPORT' }}</strong>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('calculation-import.levels.template', ['period' => $period->id, 'through' => $through->id, 'source' => $source ?? '']) }}">
                    <i class="bi bi-download" aria-hidden="true"></i>Download template
                </a>
            </div>
            <form method="POST" action="{{ route('calculation-import.levels.preview') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="period" value="{{ $period->id }}" />
                <input type="hidden" name="through" value="{{ $through->id }}" />
                <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                <div class="card-body">
                    <p class="form-text mt-0">Pilih maksimal 12 bulan dan klik Siapkan import, lalu download template. Template berisi material sesuai SOURCE dan target yang sudah tersimpan. Satu baris untuk satu PART NO ERP, UNIT, dan SOURCE. Isi target pada kolom bulan, misalnya 2026-11 dan 2026-12.</p>
                    <x-form.input name="file" label="File Excel target level stok" type="file" accept=".xlsx,.xls" required
                        help="Gunakan angka seperti 1,5 atau 0. Sel kosong dilewati; isi IKUTI untuk menghapus target bulan itu." />
                    <div class="form-text mt-3">Target hanya berlaku pada bulan yang diisi. Bulan lain perlu diisi targetnya sendiri. Material yang tidak ada di file tidak diperbarui. Stok awal diisi terpisah melalui menu Import stok awal pada perhitungan.</div>
                </div>
                <div class="card-footer text-end">
                    <button class="btn btn-primary" type="submit"><i class="bi bi-upload" aria-hidden="true"></i>Upload &amp; preview</button>
                </div>
            </form>
        </div>
    @else
        <x-alert type="info">Tambahkan bulan forecast melalui SO terlebih dahulu untuk menyiapkan template import.</x-alert>
    @endif
    @if ($batch)
        <div class="card mb-4" data-level-import-preview>
            <div class="card-header d-flex flex-wrap justify-content-between gap-2">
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
                    <x-alert type="success">Import tersimpan. {{ $batch->summary['changed_cells'] ?? 0 }} target diperbarui; PO dan estimasi stok mengikuti target setiap bulan.</x-alert>
                @elseif ($batch->status === 'invalid')
                    <x-alert type="warning">Target belum disimpan. Perbaiki seluruh kesalahan, lalu upload ulang.</x-alert>
                @else
                    <x-alert type="info">Periksa target lama → baru sebelum konfirmasi. Preview berlaku 30 menit. Perubahan target, BOM, atau SO memerlukan preview ulang.</x-alert>
                @endif
                <a class="btn btn-light btn-sm" href="{{ route('calculation-import.levels.source', $batch) }}">Download file asli</a>
            </div>
            <x-table aria-label="Preview import target level stok">
                <thead><tr>
                    <th scope="col">Baris</th><th scope="col">SOURCE</th><th scope="col">PART NO ERP</th><th scope="col">UNIT</th>
                    @foreach ($months as $month)<th scope="col" class="numeric">{{ substr($month, 0, 7) }}</th>@endforeach
                    <th scope="col">Validasi</th>
                </tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($values = $row->normalized_values)
                        <tr>
                            <td>{{ $row->line_number }}</td><td>{{ $values['source'] }}</td>
                            <td class="code">{{ $values['part_no_erp'] ?? '—' }}</td><td>{{ $values['unit'] ?? 'Tanpa UNIT' }}</td>
                            @foreach ($months as $month)
                                <td class="numeric">
                                    @if (array_key_exists($month, $row->differences))
                                        @php($difference = $row->differences[$month])
                                        <span>{{ $difference['before'] === null ? 'Belum diisi' : $format($difference['before']) }}</span>
                                        <span aria-label="menjadi"> → </span>
                                        <strong>{{ $difference['action'] === 'reset' ? 'Belum diisi' : $format($difference['after']) }}</strong>
                                    @else
                                        <span class="text-secondary">Dilewati</span>
                                    @endif
                                </td>
                            @endforeach
                            <td>
                                @forelse ($row->errors as $message)
                                    <div class="text-danger">{{ $message }}</div>
                                @empty
                                    <span class="{{ $row->status === 'skipped' ? 'text-secondary' : 'text-success' }}">{{ $row->status === 'skipped' ? 'Tidak ada target diisi' : 'Valid' }}</span>
                                @endforelse
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
            @if ($batch->status === 'preview' && ! $batch->failed_rows && ! ($batch->summary['errors'] ?? []))
                <form method="POST" action="{{ route('calculation-import.levels.commit', $batch) }}" class="card-footer" data-level-import-confirm>
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirmed" value="1" id="confirmed" required />
                        <label class="form-check-label" for="confirmed">Saya sudah memeriksa seluruh target material dan bulan yang akan diperbarui.</label>
                    </div>
                    <button class="btn btn-primary" type="submit">Konfirmasi &amp; simpan import</button>
                </form>
            @endif
        </div>
    @endif
    @if ($history->isNotEmpty())
        <div class="card">
            <div class="card-header"><strong>Import level stok saya</strong></div>
            <x-table>
                <thead><tr><th>File</th><th>Periode</th><th>Status</th><th class="numeric">Baris</th></tr></thead>
                <tbody>@foreach ($history as $item)<tr>
                    <td><a href="{{ route('calculation-import.levels.show', $item) }}">{{ $item->filename }}</a></td>
                    <td>{{ $item->base_month->format('M-Y') }} – {{ $item->end_month->format('M-Y') }}</td>
                    <td><x-status-badge :status="$item->status" /></td><td class="numeric">{{ $item->total_rows }}</td>
                </tr>@endforeach</tbody>
            </x-table>
        </div>
    @endif
@endsection
