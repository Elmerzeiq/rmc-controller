@extends('layouts.app')
@section('title', 'Import stok awal')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Calculation Material" title="Import stok awal" subtitle="Import saldo awal material melalui Excel tanpa mengubah target level stok.">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period?->id, 'source' => $source ?? '']) }}">Kembali ke perhitungan</a>
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" action="{{ route('calculation-import.opening.create') }}" class="filter-bar border-0">
            <div>
                <label class="form-label" for="period">Bulan perhitungan</label>
                <select class="form-select" id="period" name="period" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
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
        <div class="card mb-4" data-opening-import-upload>
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <strong>{{ $period->month->translatedFormat('F Y') }} · {{ $source ?? 'LOCAL & IMPORT' }}</strong>
                <a class="btn btn-outline-primary btn-sm" href="{{ route('calculation-import.opening.template', ['period' => $period->id, 'source' => $source ?? '']) }}">
                    <i class="bi bi-download" aria-hidden="true"></i>Download template
                </a>
            </div>
            <form method="POST" action="{{ route('calculation-import.opening.preview') }}" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="period" value="{{ $period->id }}" />
                
                <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                <div class="card-body">
                    <p class="form-text mt-0">Pilih bulan perhitungan dan SOURCE, lalu download template. Template hanya memuat material yang stok awalnya masih dapat diisi atau diubah. Isi stok akhir bulan sebelumnya pada kolom STOK AWAL. Satu baris untuk satu PART NO ERP, UNIT, dan SOURCE.</p>
                    <x-form.input name="file" label="File Excel stok awal" type="file" accept=".xlsx,.xls" required
                        help="Gunakan angka tidak negatif tanpa pemisah ribuan. Sel kosong dilewati; 0 berarti stok nol. Maksimal 14 digit dan 6 desimal." />
                    <div class="form-text mt-3">Target level stok tetap dipertahankan. Bulan berikutnya mengikuti stok akhir atau hasil tutup bulan. Material di luar file tidak diperbarui. Bulan yang terkait penutupan tidak dapat diubah.</div>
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
        <div class="card mb-4" data-opening-import-preview>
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
                    <x-alert type="success">Import tersimpan. {{ $batch->summary['changed_cells'] ?? 0 }} stok awal diperbarui. Target level stok tetap dipertahankan; perhitungan stok diperbarui.</x-alert>
                @elseif ($batch->status === 'invalid')
                    <x-alert type="warning">Stok awal belum disimpan. Perbaiki seluruh kesalahan, lalu upload ulang.</x-alert>
                @else
                    <x-alert type="info">Periksa stok awal lama → baru sebelum konfirmasi. Preview berlaku 30 menit. Perubahan stok awal, BOM, atau SO memerlukan preview ulang.</x-alert>
                @endif
                <a class="btn btn-light btn-sm" href="{{ route('calculation-import.opening.source', $batch) }}">Download file asli</a>
            </div>
            <x-table aria-label="Preview import stok awal">
                <thead><tr>
                    <th scope="col">Baris</th><th scope="col">SOURCE</th><th scope="col">PART NO ERP</th><th scope="col">UNIT</th>
                    @foreach ($months as $month)<th scope="col" class="numeric">Stok awal {{ substr($month, 0, 7) }}</th>@endforeach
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
                                    <span class="{{ $row->status === 'skipped' ? 'text-secondary' : 'text-success' }}">{{ $row->status === 'skipped' ? 'Tidak ada stok awal diisi' : 'Valid' }}</span>
                                @endforelse
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
            @if ($batch->status === 'preview' && ! $batch->failed_rows && ! ($batch->summary['errors'] ?? []))
                <form method="POST" action="{{ route('calculation-import.opening.commit', $batch) }}" class="card-footer" data-opening-import-confirm>
                    @csrf
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirmed" value="1" id="confirmed" required />
                        <label class="form-check-label" for="confirmed">Saya sudah memeriksa seluruh stok awal material yang akan diperbarui.</label>
                    </div>
                    <button class="btn btn-primary" type="submit">Konfirmasi &amp; simpan import</button>
                </form>
            @endif
        </div>
    @endif
    @if ($history->isNotEmpty())
        <div class="card">
            <div class="card-header"><strong>Import stok awal saya</strong></div>
            <x-table>
                <thead><tr><th>File</th><th>Periode</th><th>Status</th><th class="numeric">Baris</th></tr></thead>
                <tbody>@foreach ($history as $item)<tr>
                    <td><a href="{{ route('calculation-import.opening.show', $item) }}">{{ $item->filename }}</a></td>
                    <td>{{ $item->base_month->format('M-Y') }}</td>
                    <td><x-status-badge :status="$item->status" /></td><td class="numeric">{{ $item->total_rows }}</td>
                </tr>@endforeach</tbody>
            </x-table>
        </div>
    @endif
@endsection
