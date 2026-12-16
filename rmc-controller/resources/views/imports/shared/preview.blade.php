@extends('layouts.app')
@section('title', 'Detail impor ' . $type)
@section('content')
    <x-page-header
        :title="'Detail impor ' . $type"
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
    @if ($type === 'SO' && isset($batch->summary['sheet_name']))
        <p class="text-secondary">Sheet sumber: <strong>{{ $batch->summary['sheet_name'] }}</strong>. Hanya data dari sheet ini yang diproses.</p>
    @endif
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
                <div class="text-secondary small mb-2">Status impor</div>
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
    @if ($type === 'SO' && $batch->committed_at)
        @can('import.view')
            <x-alert type="info">
                <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap">
                    <span>
                        Lihat data SO yang sudah dikonfirmasi atau kebutuhan material dari BOM Conversion untuk rencana aktif ini.
                    </span>
                    <div class="d-flex gap-2 flex-wrap">
                        <a
                            class="btn btn-light btn-sm"
                            href="{{ route('sales-orders.index', []) }}"
                        >
                            <i class="bi bi-table"></i>
                            Lihat Data SO
                        </a>
                        <a
                            class="btn btn-primary btn-sm"
                            href="{{ route('bom-conversion.index', []) }}"
                        >
                            <i class="bi bi-diagram-3"></i>
                            Lihat BOM Conversion
                        </a>
                    </div>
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
            Arsip BOM dengan format periode lama. Reprocess akan membuat preview master BOM tetap untuk dipakai pada seluruh periode.
        </x-alert>
    @endif
    <div class="card mb-4">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="eyebrow mb-2">Periode terpilih</div>
                    {{
                        $batch->mode === 'master'
                            ? 'Master tetap'
                            : $batch->base_month?->format('M Y') . ' — ' . $batch->end_month?->format('M Y')
                    }}
                </div>
                <div class="col-md-4">
                    <div class="eyebrow mb-2">Mode / pengguna</div>
                    {{
                        [
                            'master' => 'Tambah / perbarui master',
                            'manual' => 'Input manual SO',
                            'new' => 'Import awal',
                            'upsert' => 'Tambah/perbarui SO',
                            'continue' => 'Tambah bulan',
                            'revise' => 'Revisi bulan',
                        ][$batch->mode] ?? $batch->mode
                    }} · {{ $batch->user->name }}
                </div>
                <div class="col-md-4">
                    <div class="eyebrow mb-2">Diunggah</div>
                    {{ $batch->created_at->format('d M Y H:i') }}
                </div>
            </div>
            @if ($batch->summary['ignored_column_count'] ?? 0)
                <x-alert type="warning" class="mt-3 mb-0">{{ $batch->summary['ignored_column_count'] }} kolom diabaikan.</x-alert>
            @endif
            @if ($batch->summary['duplicate_detected'] ?? false)
                <x-alert type="warning" class="mt-3 mb-0">
                    File duplikat terdeteksi. {{
                        $batch->summary['allow_duplicate'] ?? false
                            ? 'Pemakaian ulang file diizinkan secara eksplisit.'
                            : 'Gunakan file revisi berbeda atau opsi pemulihan versi.'
                    }}
                </x-alert>
            @endif
        </div>
    </div>
    @if ($type === 'BOM' && isset($batch->summary['bom_grouping']))
        @php $bomGrouping = $batch->summary['bom_grouping']; @endphp
        <div class="card mb-4" data-bom-grouping>
            <div class="card-header"><strong>Hasil penggabungan BOM</strong></div>
            <div class="card-body">
                <p class="mb-2">{{ $batch->valid_rows }} baris sumber valid menghasilkan {{ $bomGrouping['effective_rows'] }} baris master BOM.
                    {{ $bomGrouping['duplicate_rows'] }} baris duplikat identik digabung dan disimpan sekali.
                    {{ $bomGrouping['unchanged_rows'] ?? 0 }} baris yang sudah sama persis dengan master aktif dilewati.</p>
                @if (! empty($batch->summary['material_size_updates']))
                    <p class="mb-2">{{ count($batch->summary['material_size_updates']) }} baris master aktif lain akan diperbarui otomatis untuk mengisi ukuran material.</p>
                @endif
                <p class="small text-secondary mb-0">Seluruh data BOM dibandingkan setelah normalisasi.
                    Jika satu nilai berbeda, baris dianggap BOM berbeda dan ditambahkan; BOM lama tetap aktif.
                    Nonaktifkan BOM lama jika baris baru menggantikannya. USE tidak dijumlahkan dan semua baris sumber diarsipkan.</p>
                @if ($bomGrouping['groups'])
                    <details class="mt-3">
                        <summary>Rincian baris yang digabung</summary>
                        <ul class="small ps-3 mt-2 mb-0">
                            @foreach ($bomGrouping['groups'] as $group)
                                <li>Baris {{ implode(', ', $group['duplicate_lines']) }} digabung ke baris {{ $group['first_line'] }}.</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </div>
        </div>
    @endif
    @if ($type === 'SO' && isset($batch->summary['so_grouping']))
        @php $grouping = $batch->summary['so_grouping']; @endphp
        <div class="card mb-4" data-so-grouping>
            <div class="card-header"><strong>Hasil pengelompokan SO</strong></div>
            <div class="card-body">
                <p class="mb-2">{{ $batch->total_rows }} baris sumber menghasilkan {{ $grouping['effective_rows'] }} identitas SO valid.
                    {{ $grouping['merged_rows'] }} baris dengan qty berbeda dijumlahkan;
                    {{ $grouping['duplicate_rows'] }} baris dengan qty seluruh bulan terpilih yang sama dihitung sekali.</p>
                <p class="small text-secondary mb-0">Pengelompokan memakai Customer Code, Destination, Erp No, PART NO., dan Model Code.
                    Qty kosong dan angka 0 diperlakukan sama. Hasil ini dipakai oleh Data SO, BOM Conversion, dan Akumulasi Material setelah konfirmasi. Semua baris sumber tetap diarsipkan.</p>
            </div>
            @if ($grouping['groups'])
                <x-table>
                    <thead>
                        <tr>
                            <th>Customer / Destination</th><th>Erp No / PART NO. / Model Code</th>
                            <th>Baris sumber</th><th>Baris dijumlahkan</th><th>Pengulangan dihitung sekali</th>
                            @foreach ($batch->summary['months'] as $month)
                                <th class="numeric">{{ \Carbon\Carbon::parse($month)->format('M-y') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($grouping['groups'] as $group)
                            <tr>
                                <td>{{ $group['values']['customer_code'] }} / {{ $group['values']['destination'] ?? '—' }}</td>
                                <td>{{ $group['values']['erp_no'] }} / {{ $group['values']['part_no'] ?? '—' }} / {{ $group['values']['model_code'] ?? '—' }}</td>
                                <td>{{ implode(', ', $group['source_lines']) }}</td>
                                <td>{{ implode(', ', $group['counted_lines']) }}</td>
                                <td>{{ $group['duplicate_lines'] ? implode(', ', $group['duplicate_lines']) : '—' }}</td>
                                @foreach ($batch->summary['months'] as $month)
                                    <td class="numeric">@number($group['values']['months'][$month]['quantity'] ?? null)</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            @endif
        </div>
    @endif
    @if ($batch->mode === 'upsert')
        <x-alert type="info">
            Hanya SO dan bulan dengan qty yang diisi pada file ini yang ditambah atau diperbarui.
            SO lain dan bulan di luar rentang terpilih tetap tersimpan. Qty 0 disimpan sebagai nol.
        </x-alert>
    @endif
    @if (in_array($batch->mode, ['upsert', 'revise'], true))
        <div class="card mb-4">
            <div class="card-header">
                {{ $batch->mode === 'upsert' ? 'Dampak tambah/perbarui SO per bulan' : 'Dampak revisi per bulan' }}
            </div>
            <x-table>
                <thead>
                    <tr>
                        <th>Bulan</th>
                        <th class="numeric">Total qty sebelum</th>
                        <th class="numeric">Total qty setelah</th>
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
                <p class="small text-secondary">
                    @if ($batch->mode === 'upsert')
                        Total setelah menyertakan qty SO lain yang tetap tersimpan.
                        Hanya qty pada identitas SO dan bulan yang diisi pada file yang diperbarui.
                    @else
                        Revisi mengganti seluruh dataset {{ $type }} dalam rentang ini.
                        SO yang tidak ada di file tidak lagi aktif pada bulan terpilih.
                    @endif
                </p>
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
                    <p class="small mt-3 mb-0">Hasil perhitungan ditinjau ulang mulai {{ implode(', ', array_map(fn($m) => \Carbon\Carbon::parse($m)->format('M Y'), $batch->summary['roll_forward_affected'])) }}. BOM Conversion mengikuti kuantitas SO aktif setelah impor dikonfirmasi.</p>
                @endif
            </div>
        </div>
    @endif
    @if ($type === 'BOM')
        @if (($batch->summary['material_size_updates'] ?? []))
            <div class="card mb-4" data-bom-size-updates>
                <div class="card-header"><strong>Pengisian otomatis ukuran material</strong></div>
                <div class="card-body">
                    <p class="mb-2">{{ count(($batch->summary['material_size_updates'] ?? [])) }} baris BOM aktif lainnya {{ ($batch->committed_at !== null) ? 'telah' : 'akan' }} diisi karena seluruh PART NO OLD sama. Ukuran yang sudah terisi tetap dipertahankan dan setiap baris dapat diedit sendiri.</p>
                    <ul class="mb-0">
                        @foreach (collect(($batch->summary['material_size_updates'] ?? []))->groupBy(fn ($update) => json_encode([$update['part_no_old'], $update['ukuran_material']])) as $group)
                            <li>
                                {{ $group->first()['part_no_old'] }}:
                                @integer($group->first()['ukuran_material'])
                                ({{ $group->count() }} baris)
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    @endif
    @if ($batch->mode === 'master')
        <x-alert type="info">
            Import menambah atau memperbarui master BOM. Relasi yang tidak ada di file tetap aktif. Perubahan berlaku
            pada perhitungan aktif seluruh periode.
        </x-alert>
    @endif
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>Data impor</span>
            <span class="small text-secondary">
                {{ $type === 'SO' ? 'Kolom sesuai periode forecast' : 'Kolom sesuai file sumber' }}
            </span>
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
            @php
                $activeBomCodes = $type === 'SO'
                    ? \App\Models\BomMaster::currentMaster()
                        ->whereIn('part_no_fg_erp', $rows->getCollection()->map(fn ($row) => $row->normalized_values['erp_no'] ?? null)->filter()->uniqueStrict())
                        ->pluck('part_no_fg_erp')->all()
                    : [];
            @endphp
            <x-table>
                <thead>
                    <tr>
                        <th class="sticky-cell validation-cell">Validasi</th>
                        @if ($type === 'SO')
                            <th>VALIDASI BOM</th>
                        @endif
                        @foreach ($previewHeaders as $header)
                            <th>{{ $header ?: '(Header kosong)' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td class="sticky-cell validation-cell">
                                <x-status-badge :status="$row->status" />
                                @foreach ($row->errors as $error)
                                    <div class="text-danger small mt-2">{{ $error }}</div>
                                @endforeach
                                @if ($row->warnings)
                                    <details class="mt-2">
                                        <summary>{{ count($row->warnings) }} catatan</summary>
                                        <ul class="small text-secondary ps-3 mt-2">
                                            @foreach ($row->warnings as $warning)
                                                <li>{{ $warning }}</li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </td>
                            @if ($type === 'SO')
                                @php
                                    $bomMatched = in_array($row->normalized_values['erp_no'] ?? null, $activeBomCodes, true);
                                @endphp
                                <td>
                                    <span @class(['badge', 'text-bg-success' => $bomMatched, 'text-bg-warning' => ! $bomMatched])>
                                        {{ $bomMatched ? 'OK' : 'CEK' }}
                                    </span>
                                </td>
                            @endif
                            @foreach ($previewHeaders as $i => $header)
                                @php
                                    $value = $row->raw_values[$i] ?? null;
                                    $bomUse = $type === 'BOM'
                                        && ($batch->header_mapping[$i]['field'] ?? null) === 'use';
                                    $zeroUse = $type === 'BOM'
                                        && ($batch->header_mapping[$i]['field'] ?? null) === 'use'
                                        && ($value === null || (is_string($value) && trim($value) === ''))
                                        && ($row->normalized_values['use'] ?? null) === '0.000000';
                                    $autoSize = $type === 'BOM'
                                        && ($batch->header_mapping[$i]['field'] ?? null) === 'ukuran_material'
                                        && ($value === null || $value === '')
                                        && ($row->normalized_values['ukuran_material'] ?? null) !== null;
                                @endphp
                                <td>
                                    @if ($zeroUse)
                                        0
                                        <small class="text-secondary d-block">USE wajib diisi</small>
                                    @elseif ($autoSize)
                                        @integer($row->normalized_values['ukuran_material'])
                                        <small class="text-secondary d-block">Diisi otomatis</small>
                                    @elseif (is_array($value))
                                        <span title="{{ $value['formula'] ?? '' }}">
                                            {{ $value['cached'] ?? 'Tidak ada cached value' }}
                                        </span>
                                        <small class="text-secondary d-block">Formula sumber tersimpan</small>
                                    @else
                                        {{ $value ?? '—' }}
                                        @if ($bomUse && ($row->normalized_values['use'] ?? null) !== null)
                                            <small class="text-secondary d-block">
                                                Diimport sebagai {{ \App\Models\BomMaster::formatUse($row->normalized_values['use']) }}
                                            </small>
                                        @endif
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
                    data-confirm="{{ $type === 'BOM' ? 'Simpan hasil import BOM? ' . ($batch->summary['bom_grouping']['commit_rows'] ?? $batch->total_rows) . ' baris BOM akan ditambahkan; ' . ($batch->summary['bom_grouping']['unchanged_rows'] ?? 0) . ' baris yang sama persis akan dilewati. Baris BOM lama tetap aktif.' . (! empty($batch->summary['material_size_updates']) ? ' ' . count($batch->summary['material_size_updates']) . ' baris lain akan diperbarui otomatis untuk mengisi ukuran.' : '') : 'Commit ' . ($batch->summary['so_grouping']['effective_rows'] ?? $batch->total_rows) . ' identitas SO hasil pengelompokan? ' . ($batch->mode === 'revise' ? 'Seluruh SO pada bulan terpilih akan diganti. SO yang tidak ada di file tidak lagi aktif; versi lama tetap tersimpan.' : '') }}"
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
