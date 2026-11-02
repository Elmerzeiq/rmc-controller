@extends('layouts.app')
@section('title', 'Overview')
@section('content')
    <x-page-header
        title="SO & BOM overview"
        subtitle="Pantau sales order, master BOM, dan kebutuhan material hasil konversi."
        section="Workspace"
    >
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('imports.bom.index') }}">
                <i class="bi bi-cloud-arrow-up"></i>
                Import BOM
            </a>
            <a class="btn btn-primary" href="{{ route('sales-orders.create', $cycle ? ['cycle' => $cycle->id] : []) }}">
                <i class="bi bi-plus-lg"></i>
                Input SO
            </a>
        @endcan
    </x-page-header>
    <div class="d-flex justify-content-between align-items-center mb-4 gap-3 flex-wrap">
        <div class="d-flex align-items-center gap-2">
            <span class="badge badge-soft-teal">
                <i class="bi bi-circle-fill me-1" style="font-size: 5px"></i>
                {{ $cycle ? 'Planning cycle' : 'Workspace siap' }}
            </span>
            <span class="small text-secondary">{{ $cycle?->name ?? 'Mulai dengan memilih periode sumber' }}</span>
        </div>
        <form method="GET" class="d-flex gap-2">
            <select class="form-select" name="cycle" aria-label="Siklus aktif">
                <option value="">Pilih planning cycle</option>
                @foreach ($cycles as $option)
                    <option value="{{ $option->id }}" @selected($cycle?->id === $option->id)>
                        {{ $option->name }}
                    </option>
                @endforeach
            </select>
            <button class="btn btn-light" type="submit">Tampilkan</button>
        </form>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <x-summary-card
                label="Material aktif"
                :value="$counts['materials']"
                icon="layers"
                caption="Kode material unik di BOM aktif"
            />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-summary-card
                label="Part finished goods"
                :value="$counts['fgs']"
                icon="box-seam"
                caption="ERP FG untuk pencocokan SO–BOM"
            />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-summary-card
                label="Material LOCAL"
                :value="$counts['local']"
                icon="geo-alt"
                caption="Master BOM seluruh siklus"
            />
        </div>
        <div class="col-sm-6 col-xl-3">
            <x-summary-card
                label="Material IMPORT"
                :value="$counts['import']"
                icon="globe2"
                caption="Master BOM seluruh siklus"
            />
        </div>
    </div>
    <div class="row g-4 mb-4">
        <div class="col-xl-8">
            <x-card title="Horizon perencanaan">
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <div class="eyebrow mb-2">Siklus terpilih</div>
                        <div class="h5 fw-bold">{{ $cycle?->name ?? 'Belum ada planning cycle' }}</div>
                        <div class="small text-secondary">
                            {{
                                $cycle
                                    ? $cycle->base_month->format('M Y') . ' — ' . $cycle->end_month->format('M Y')
                                    : 'Impor SO atau buat siklus untuk menyiapkan periode.'
                            }}
                        </div>
                    </div>
                    <span class="badge badge-soft-gray">{{ $periods->count() }} bulan</span>
                </div>
                @if ($periods->count())
                    <div class="period-strip mt-4">
                        @foreach ($periods as $period)
                            <span class="period-chip">
                                {{ $period->month->format('M Y') }}
                                @if ($loop->first)
                                    <span class="ms-2 badge badge-soft-teal">BASE</span>
                                @endif
                            </span>
                        @endforeach
                    </div>
                    <div class="d-flex gap-4 mt-4 pt-3 border-top">
                        <span class="small text-secondary">
                            <strong class="text-dark">{{ $soRowCount }}</strong>
                            baris SO aktif
                        </span>
                        <a href="{{ route('cycles.show', $cycle) }}" class="small text-decoration-none">
                            Detail siklus
                            <i class="bi bi-arrow-right ms-2"></i>
                        </a>
                    </div>
                @else
                    <div class="panel-note mt-4">
                        Import master BOM, lalu pilih Base Month dan bulan akhir saat mengunggah SO.
                    </div>
                @endif
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="Kesiapan SO & BOM">
                <div class="d-flex gap-3 align-items-center mb-3">
                    <span class="stat-icon"><i class="bi bi-shield-check"></i></span>
                    <div>
                        <div class="h4 mb-0 fw-bold">{{ $issueCount }}</div>
                        <div class="small text-secondary">FG tanpa BOM atau bulan tanpa SO</div>
                    </div>
                </div>
                <p class="text-secondary small">Cocokkan ERP finished goods, lengkapi periode, lalu tinjau kebutuhan material.</p>
                <a
                    class="btn btn-outline-primary w-100"
                    href="{{ route('bom-conversion.index', ['cycle' => $cycle?->id]) }}"
                >
                    Lihat BOM Conversion
                    <i class="bi bi-arrow-up-right ms-auto"></i>
                </a>
            </x-card>
        </div>
    </div>
    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>Aktivitas import terakhir</span>
                    <a class="text-decoration-none small" href="{{ route('imports.so.history') }}">
                        Lihat riwayat
                        <i class="bi bi-arrow-right ms-2"></i>
                    </a>
                </div>
                @if ($batches->count())
                    <x-table>
                        <thead>
                            <tr>
                                <th>File sumber</th>
                                <th>Jenis</th>
                                <th>Periode</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($batches as $batch)
                                <tr>
                                    <td>
                                        <div class="fw-semibold text-truncate" style="max-width: 230px">
                                            {{ $batch->filename }}
                                        </div>
                                        <div class="small text-secondary mt-1">
                                            {{ $batch->created_at->format('d M Y, H:i') }} · {{ $batch->user->name }}
                                        </div>
                                    </td>
                                    <td><span class="badge badge-soft-gray">{{ $batch->type }}</span></td>
                                    <td>
                                        {{
                                            $batch->mode === 'master'
                                                ? 'Master tetap'
                                                : $batch->base_month?->format('M y') . ' — ' . $batch->end_month?->format('M y')
                                        }}
                                    </td>
                                    <td><x-status-badge :status="$batch->status" /></td>
                                    <td>
                                        <a
                                            class="btn btn-light btn-sm"
                                            href="{{ route('imports.' . strtolower($batch->type) . '.show', $batch) }}"
                                            aria-label="Detail import"
                                        >
                                            <i class="bi bi-arrow-up-right"></i>
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                @else
                    <x-empty-state
                        icon="file-earmark-spreadsheet"
                        title="Belum ada aktivitas import"
                        message="Unggah sumber SO dan BOM untuk membangun kebutuhan material pada periode yang Anda pilih."
                    />
                @endif
            </div>
        </div>
        <div class="col-xl-4">
            <x-card title="Alur kerja SO & BOM">
                @foreach ([
                        ['01', 'Siapkan master BOM', 'Import FG, material, dan USE untuk seluruh siklus.'],
                        ['02', 'Import SO', 'Pilih periode, lalu cocokkan FG ke master BOM.'],
                        ['03', 'BOM Conversion', 'Tinjau kebutuhan material per bulan dan export Excel.']
                    ]
                    as [$n, $title, $description])
                    <div class="d-flex gap-3 {{ !$loop->last ? 'mb-4' : '' }}">
                        <span class="step-number flex-shrink-0">{{ $n }}</span>
                        <div>
                            <div class="fw-semibold small">{{ $title }}</div>
                            <div class="text-secondary mt-1" style="font-size: 0.73rem">{{ $description }}</div>
                        </div>
                    </div>
                @endforeach
            </x-card>
        </div>
    </div>
@endsection
