@extends('layouts.app')
@section('title', 'Ringkasan Operasional')
@section('content')
    <x-page-header title="Ringkasan Operasional" section="Workspace" subtitle="Periksa kesiapan data dan lanjutkan pekerjaan dari satu halaman.">
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('imports.bom.index') }}">Import BOM</a>
            <a class="btn btn-primary" href="{{ route('sales-orders.create') }}">Input SO</a>
        @endcan
    </x-page-header>

    <div class="row g-4 mb-4">
        <div class="col-xl-8">
            <x-card title="Kesiapan data">
                <p class="small text-secondary mb-3">
                    Pemeriksaan SO dan BOM mencakup seluruh periode tersedia.
                    Stok awal dan MIN diperiksa untuk {{ $currentMonth->translatedFormat('F Y') }}; jumlah dihitung per material, SOURCE, dan UNIT.
                </p>
                @if ($materialKeys->isEmpty())
                    <div class="alert alert-info mb-3">Belum ada material BOM aktif. Lengkapi BOM sebelum memeriksa kesiapan persediaan.</div>
                @elseif (! $currentPeriod)
                    <div class="alert alert-warning mb-3">Periode SO {{ $currentMonth->translatedFormat('F Y') }} belum tersedia. Tambahkan SO bulan ini untuk menyiapkan laporan A3.</div>
                @endif
                @php
                    $checks = [
                        ['field' => 'unmatched_fg', 'label' => 'FG tanpa BOM aktif', 'value' => $coverage['unmatched']->count(), 'note' => 'FG dari SO aktif yang belum mempunyai pasangan BOM.'],
                        ['field' => 'missing_so', 'label' => 'Bulan tanpa SO aktif', 'value' => count($coverage['missing_period_ids']), 'note' => 'Periode yang tersedia tetapi belum memiliki data SO aktif.'],
                        ['field' => 'missing_reports', 'label' => 'Material tanpa laporan A3 bulan ini', 'value' => $readiness['missing_reports'], 'note' => 'Buka A3 Report bulan ini setelah periode SO tersedia.'],
                        ['field' => 'incomplete_beginning', 'label' => 'Stok awal gudang belum lengkap', 'value' => $readiness['incomplete_beginning'], 'note' => 'Material dengan saldo awal belum diisi pada sedikitnya satu gudang. Nilai 0 dianggap lengkap.'],
                        ['field' => 'missing_minimum', 'label' => 'MIN bulan ini belum diatur', 'value' => $readiness['missing_minimum'], 'note' => 'Diperiksa pada material yang laporan A3 bulan ini sudah tersedia. MIN diisi per bulan.'],
                    ];
                @endphp
                <div class="list-group list-group-flush">
                    @foreach ($checks as $check)
                        <div class="list-group-item px-0 d-flex justify-content-between align-items-start gap-3" data-overview-check="{{ $check['field'] }}">
                            <div>
                                <div class="fw-semibold">{{ $check['label'] }}</div>
                                <div class="small text-secondary">{{ $check['note'] }}</div>
                            </div>
                            <span class="badge {{ $check['value'] > 0 ? 'badge-soft-amber' : 'badge-soft-teal' }}" data-overview-count>{{ number_format($check['value']) }}</span>
                        </div>
                    @endforeach
                </div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    @can('import.view')
                        <a class="btn btn-light btn-sm" href="{{ route('bom-conversion.index') }}">Periksa SO &amp; BOM</a>
                    @endcan
                    @can('a3.view')
                        <a class="btn btn-light btn-sm" href="{{ route('a3-report.index', $currentPeriod ? ['period' => $currentPeriod->id, 'source' => ''] : []) }}">Buka A3 Report</a>
                    @endcan
                </div>
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="Akses cepat">
                <div class="d-grid gap-2">
                    @can('import.view')
                        <a class="btn btn-light text-start" href="{{ route('sales-orders.index') }}"><i class="bi bi-table me-2" aria-hidden="true"></i>Data SO</a>
                        <a class="btn btn-light text-start" href="{{ route('bom-conversion.index') }}"><i class="bi bi-diagram-3 me-2" aria-hidden="true"></i>BOM Conversion</a>
                        <a class="btn btn-light text-start" href="{{ route('calculation-import.index') }}"><i class="bi bi-globe2 me-2" aria-hidden="true"></i>Calculation Material</a>
                    @endcan
                    @can('a3.view')
                        <a class="btn btn-light text-start" href="{{ route('dashboard-a3.index') }}"><i class="bi bi-graph-up me-2" aria-hidden="true"></i>Dashboard A3</a>
                        <a class="btn btn-light text-start" href="{{ route('a3-report.index') }}"><i class="bi bi-table me-2" aria-hidden="true"></i>A3 Report</a>
                    @endcan
                    @can('master.view')
                        <a class="btn btn-light text-start" href="{{ route('bom.index') }}"><i class="bi bi-diagram-3 me-2" aria-hidden="true"></i>BOM Master</a>
                    @endcan
                </div>
            </x-card>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="col-xl-7">
            <x-card title="Periode SO tersedia">
                <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                    <span class="fw-semibold">{{ $periods->count() }} periode bulanan</span>
                    <span class="badge badge-soft-teal">{{ $soRowCount }} baris SO aktif</span>
                </div>
                @if ($periods->isNotEmpty())
                    <div class="period-strip">
                        @foreach ($periods as $period)
                            @can('import.view')
                                <a class="period-chip text-decoration-none" href="{{ route('sales-orders.index', ['period' => $period->id]) }}">{{ $period->month->format('M Y') }}</a>
                            @else
                                <span class="period-chip">{{ $period->month->format('M Y') }}</span>
                            @endcan
                        @endforeach
                    </div>
                @else
                    <p class="text-secondary mb-0">Siapkan master BOM, lalu input atau import SO untuk menambahkan periode pertama.</p>
                @endif
                <p class="small text-secondary mb-0 mt-3">Pembaruan SO terakhir: {{ $lastSoUpdate?->format('d/m/Y H:i') ?? 'Belum ada penyimpanan SO' }}.</p>
            </x-card>
        </div>
        <div class="col-xl-5">
            <x-card title="Status penutupan bulan">
                @foreach ($closings as $source => $closing)
                    <div class="{{ $loop->last ? '' : 'border-bottom pb-3 mb-3' }}" data-overview-closing="{{ $source }}">
                        <div class="d-flex justify-content-between gap-2 align-items-start">
                            <strong>{{ $source }}</strong>
                            <span class="badge {{ $closing['closed'] ? 'badge-soft-teal' : 'badge-soft-gray' }}">{{ $closing['closed'] ? 'Ada penutupan aktif' : 'Belum ada penutupan aktif' }}</span>
                        </div>
                        <div class="small text-secondary mt-1">Bulan terakhir ditutup: {{ $closing['closed']?->month->translatedFormat('F Y') ?? 'Belum tersedia' }}.</div>
                        @if ($closing['latest']?->reopened_at)
                            <div class="small text-secondary">Penutupan {{ $closing['latest']->month->translatedFormat('F Y') }} dibuka kembali pada {{ $closing['latest']->reopened_at->format('d/m/Y H:i') }}.</div>
                        @endif
                        @can('import.manage')
                            @php($closingPeriod = $periods->first(fn ($period) => $period->month->format('Y-m') === ($closing['latest']?->month->format('Y-m') ?? $currentMonth->format('Y-m'))))
                            <a class="small d-inline-block mt-2" href="{{ route('calculation-import.closing.index', ['source' => $source, 'period' => $closingPeriod?->id]) }}">Lihat penutupan {{ $source }}</a>
                        @endcan
                    </div>
                @endforeach
            </x-card>
        </div>
    </div>

    <div class="row g-3 mb-4">
        @foreach ([['materials', 'Material aktif', 'layers'], ['fgs', 'Part finished goods', 'box-seam'], ['local', 'Material LOCAL', 'geo-alt'], ['import', 'Material IMPORT', 'globe2']] as [$key, $label, $icon])
            <div class="col-sm-6 col-xl-3"><x-summary-card :label="$label" :value="$counts[$key]" :icon="$icon" /></div>
        @endforeach
    </div>

    <div class="row g-4">
        <div class="col-xl-7">
            <x-card title="Aktivitas import terbaru">
                @can('import.view')
                    @if ($batches->isNotEmpty())
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>File / periode</th><th>Status</th><th>Pengguna / waktu</th></tr></thead>
                                <tbody>
                                    @foreach ($batches as $batch)
                                        <tr>
                                            <td>
                                                <a href="{{ route('imports.' . strtolower($batch->type) . '.show', $batch) }}">{{ $batch->filename }}</a>
                                                <div class="small text-secondary">{{ $batch->type }} · {{ $batch->base_month?->format('M Y') ?? 'Master tetap' }}{{ $batch->end_month ? ' – ' . $batch->end_month->format('M Y') : '' }}</div>
                                            </td>
                                            <td><x-status-badge :status="$batch->status" /></td>
                                            <td>{{ $batch->user?->name ?? 'Pengguna tidak tersedia' }}<div class="small text-secondary">{{ $batch->created_at?->format('d/m/Y H:i') }}</div></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="text-secondary mb-0">Belum ada aktivitas import yang dapat ditampilkan.</p>
                    @endif
                @else
                    <p class="text-secondary mb-0">Riwayat import tidak tersedia untuk izin akun ini.</p>
                @endcan
            </x-card>
        </div>
        <div class="col-xl-5">
            <x-card title="Perubahan terbaru">
                @can('audit.view')
                    <div class="list-group list-group-flush">
                        @forelse ($activities as $activity)
                            <div class="list-group-item px-0">
                                <div class="fw-semibold">{{ $activityLabels[$activity->action] }}</div>
                                <div class="small text-secondary">{{ $activity->user?->name ?? 'Sistem' }} · {{ $activity->created_at?->format('d/m/Y H:i') }}</div>
                            </div>
                        @empty
                            <p class="text-secondary mb-0">Belum ada perubahan operasional yang tercatat.</p>
                        @endforelse
                    </div>
                    <a class="btn btn-light btn-sm mt-3" href="{{ route('audit.index') }}">Lihat Audit Log</a>
                @else
                    <p class="text-secondary mb-0">Riwayat perubahan tidak tersedia untuk izin akun ini.</p>
                @endcan
            </x-card>
        </div>
    </div>
@endsection
