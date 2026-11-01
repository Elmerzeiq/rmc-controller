@extends('layouts.app')
@section('title', 'Batch #' . $batch->id . ' · ' . $type)
@section('content')
    <x-page-header
        :title="'Batch #' . $batch->id . ' · Import ' . $type"
        section="Preview & riwayat"
        :subtitle="$batch->filename"
    >
        <a class="btn btn-light" href="{{ route($routeKey . '.history') }}">Riwayat</a>
        <a class="btn btn-light" href="{{ route($routeKey . '.export', $batch) }}">
            <i class="bi bi-download"></i>
            Export semua kolom sumber
        </a>
        @if ($batch->stored_path)
            <a class="btn btn-light" href="{{ route($routeKey . '.source', $batch) }}">
                <i class="bi bi-file-earmark"></i>
                File asli
            </a>
        @endif
    </x-page-header>
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <x-summary-card label="Total baris" :value="$batch->total_rows" icon="list-ol" />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-summary-card label="Baris valid" :value="$batch->valid_rows" icon="check2-circle" />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-summary-card label="Baris bermasalah" :value="$batch->failed_rows" icon="exclamation-triangle" />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-card>
                <div class="text-secondary small mb-2">Status batch</div>
                <x-status-badge :status="$batch->status" />
                <div class="small text-secondary mt-3">
                    {{
                        $batch->committed_at
                            ? 'Commit ' . $batch->committed_at->format('d M Y H:i')
                            : 'Belum mengubah data operasional'
                    }}
                </div>
            </x-card>
        </div>
    </div>
    @if ($type === 'SO' && $batch->committed_at && $batch->planning_cycle_id)
        @can('import.view')
            <x-alert type="info">
                <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap">
                    <span>
                        Gabungan SO dan BOM beserta kebutuhan material per bulan tersedia di BOM Conversion untuk siklus
                        ini.
                    </span>
                    <a
                        class="btn btn-primary btn-sm"
                        href="{{ route('bom-conversion.index', ['cycle' => $batch->planning_cycle_id]) }}"
                    >
                        <i class="bi bi-diagram-3"></i>
                        Lihat BOM Conversion
                    </a>
                </div>
            </x-alert>
        @endcan
    @endif
    @if ($batch->summary['errors'] ?? [])
        <x-alert type="error">
            <strong>Commit diblokir.</strong>
            <ul class="mb-0 mt-2">
                @foreach ($batch->summary['errors'] as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif
    @if ($batch->failure_message)
        <x-alert type="error">{{ $batch->failure_message }}</x-alert>
    @endif
    @if ($type === 'BOM' && $batch->mode !== 'master')
        <x-alert type="info">
            Arsip BOM dengan format periode lama. Reprocess akan membuat preview master BOM tetap untuk dipakai lintas
            siklus.
        </x-alert>
    @endif
    <div class="card mb-4">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <div class="eyebrow mb-2">Planning cycle</div>
                    <strong>
                        {{
                            $batch->mode === 'master'
                                ? 'Seluruh siklus'
                                : $batch->cycle?->name ?? $batch->cycle_name
                        }}
                    </strong>
                </div>
                <div class="col-md-3">
                    <div class="eyebrow mb-2">Periode terpilih</div>
                    {{
                        $batch->mode === 'master'
                            ? 'Master tetap'
                            : $batch->base_month?->format('M Y') . ' — ' . $batch->end_month?->format('M Y')
                    }}
                </div>
                <div class="col-md-3">
                    <div class="eyebrow mb-2">Mode / pengguna</div>
                    {{
                        [
                            'master' => 'Tambah / perbarui master',
                            'new' => 'Siklus baru',
                            'continue' => 'Lanjut periode',
                            'revise' => 'Revisi',
                        ][$batch->mode] ?? $batch->mode
                    }} · {{ $batch->user->name }}
                </div>
                <div class="col-md-3">
                    <div class="eyebrow mb-2">Diunggah</div>
                    {{ $batch->created_at->format('d M Y H:i') }}
                </div>
            </div>
            @if ($batch->summary['ignored_headers'] ?? [])
                <div class="panel-note mt-3">
                    <strong>Kolom bulan yang diabaikan:</strong>
                    {{ implode(', ', $batch->summary['ignored_headers']) }}. Nilai mentahnya tetap disimpan dan tersedia
                    pada export sumber.
                </div>
            @endif
            @if ($batch->summary['duplicate_detected'] ?? false)
                <x-alert type="warning" class="mt-3 mb-0">
                    File duplikat terdeteksi. {{
                        $batch->summary['allow_duplicate'] ?? false
                            ? 'Pemulihan versi melalui revisi diizinkan secara eksplisit.'
                            : 'Gunakan file revisi berbeda atau opsi pemulihan versi.'
                    }}
                </x-alert>
            @endif
        </div>
    </div>
    @if ($batch->mode === 'revise')
        <div class="card mb-4">
            <div class="card-header">Dampak revisi per bulan</div>
            <x-table>
                <thead>
                    <tr>
                        <th>Bulan</th>
                        <th class="numeric">Jumlah sumber sebelumnya</th>
                        <th class="numeric">Jumlah sumber baru</th>
                        <th class="numeric">Selisih</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($batch->summary['months'] ?? [] as $month)
                        @php $total = $batch->summary['totals'][$month] ?? []; @endphp
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($month)->format('M Y') }}</td>
                            <td class="numeric">@number($total['before'] ?? null)</td>
                            <td class="numeric">@number($total['after'] ?? null)</td>
                            <td class="numeric">
                                @number(isset($total['before'], $total['after']) ? bcsub($total['after'], $total['before'], 6) : null)
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <div class="card-body">
                <p class="small text-secondary">Jumlah di atas merupakan ringkasan kuantitas sumber; rincian per identitas tersedia pada setiap baris. Revisi mengganti seluruh dataset {{ $type }} dalam rentang ini.</p>
                @if ($batch->summary['removed_rows'] ?? [])
                    <details>
                        <summary>
                            {{ count($batch->summary['removed_rows']) }} identitas lama tidak ada pada file baru
                        </summary>
                        <pre class="json-details mt-2">{{
                            json_encode(
                                $batch->summary['removed_rows'],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
                            )
                        }}</pre>
                    </details>
                @endif
                @if ($batch->summary['roll_forward_affected'] ?? [])
                    <p class="small mt-3 mb-0">Hasil perhitungan ditinjau ulang mulai {{ implode(', ', array_map(fn($m) => \Carbon\Carbon::parse($m)->format('M Y'), $batch->summary['roll_forward_affected'])) }}. BOM Conversion mengikuti kuantitas SO aktif setelah revisi dikonfirmasi.</p>
                @endif
            </div>
        </div>
    @endif
    @if ($batch->mode === 'master')
        <x-alert type="info">
            Import menambah atau memperbarui master BOM. Relasi yang tidak ada di file tetap aktif. Perubahan berlaku
            pada perhitungan aktif seluruh siklus.
        </x-alert>
    @endif
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>Preview baris & validasi</span>
            <span class="small text-secondary">Header sumber asli dipertahankan</span>
        </div>
        <form class="filter-bar" method="GET">
            <div>
                <select class="form-select" name="status" aria-label="Status baris">
                    <option value="">Semua baris</option>
                    @foreach (['valid' => 'Valid', 'invalid' => 'Bermasalah', 'committed' => 'Committed'] as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-light" type="submit">Filter baris</button>
        </form>
        @if ($rows->count())
            <x-table>
                <thead>
                    <tr>
                        <th class="sticky-cell">Baris / validasi</th>
                        @foreach ($batch->headers as $header)
                            <th>{{ $header ?: '(Header kosong)' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td class="sticky-cell wrap">
                                <div class="d-flex gap-2 align-items-center mb-2">
                                    <strong>#{{ $row->line_number }}</strong>
                                    <x-status-badge :status="$row->status" />
                                </div>
                                @foreach ($row->errors as $error)
                                    <div class="text-danger small mb-1">{{ $error }}</div>
                                @endforeach
                                @if ($row->warnings)
                                    <details>
                                        <summary>{{ count($row->warnings) }} catatan</summary>
                                        <ul class="small text-secondary ps-3 mt-2">
                                            @foreach ($row->warnings as $warning)
                                                <li>{{ $warning }}</li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                                @if ($row->differences)
                                    <details class="mt-2">
                                        <summary>Nilai lama / baru</summary>
                                        <pre class="json-details mt-2">{{
                                            json_encode(
                                                $row->differences,
                                                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
                                            )
                                        }}</pre>
                                    </details>
                                @endif
                            </td>
                            @foreach ($batch->headers as $i => $header)
                                @php $value = $row->raw_values[$i] ?? null; @endphp
                                <td>
                                    @if (is_array($value))
                                        <span title="{{ $value['formula'] ?? '' }}">
                                            {{ $value['cached'] ?? 'Tidak ada cached value' }}
                                        </span>
                                        <small class="text-secondary d-block">Formula sumber tersimpan</small>
                                    @else
                                        {{ $value ?? '—' }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$rows" />
        @else
            <x-empty-state title="Tidak ada baris untuk filter ini" />
        @endif
    </div>
    @can('import.manage')
        <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap">
            @if ($batch->stored_path)
                <form method="POST" action="{{ route($routeKey . '.reprocess', $batch) }}">
                    @csrf
                    <button class="btn btn-light" type="submit">
                        <i class="bi bi-arrow-repeat"></i>
                        Reprocess ke preview baru
                    </button>
                </form>
            @endif
            @if ($batch->status === 'preview' && ($type !== 'BOM' || $batch->mode === 'master'))
                <form
                    method="POST"
                    action="{{ route($routeKey . '.commit', $batch) }}"
                    data-confirm="Commit {{ $batch->total_rows }} baris {{ $type === 'BOM' ? 'master BOM untuk seluruh siklus' : 'untuk periode terpilih' }}? {{ $batch->mode === 'revise' ? 'Versi lama akan ditandai superseded, tanpa dihapus.' : '' }}"
                >
                    @csrf
                    <div class="form-check mb-3">
                        <input
                            type="checkbox"
                            class="form-check-input"
                            name="confirmed"
                            id="confirmed"
                            value="1"
                            required
                        />
                        <label class="form-check-label small" for="confirmed">
                            Saya sudah meninjau validasi, periode, dan dampak perubahan.
                        </label>
                    </div>
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-check2-circle"></i>
                        Konfirmasi & commit import
                    </button>
                </form>
            @endif
        </div>
    @endcan
@endsection
