@extends('layouts.app')
@section('title', 'BOM Conversion')
@section('content')
    <x-page-header
        title="BOM Conversion"
        section="Sales order"
        subtitle="Gabungan SO dan master BOM berdasarkan Erp No = PART NO FG ERP, dihitung per bulan forecast."
    >
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('sales-orders.create', []) }}">
                <i class="bi bi-file-earmark-plus"></i>
                Input SO
            </a>
        @endcan
        @if ($planning)
            <a class="btn btn-light" href="{{ route('sales-orders.index', []) }}">
                <i class="bi bi-table"></i>
                Data SO
            </a>
            <a
                class="btn btn-light"
                href="{{ route('material-accumulation.index', [...request()->only('period', 'source'), ]) }}"
            >
                <i class="bi bi-collection"></i>
                Akumulasi Material
            </a>
            <a
                class="btn btn-primary"
                href="{{ route('bom-conversion.index', [...request()->except('page'), 'export' => 1]) }}"
            >
                <i class="bi bi-download"></i>
                Export Excel
            </a>
        @endif
    </x-page-header>
    <div class="card mb-4">
        <form class="filter-bar border-0" method="GET" action="{{ route('bom-conversion.index') }}">
            @if ($columnFilters)
                <input type="hidden" name="filters" value="{{ json_encode($columnFilters) }}" />
            @endif

            <div>
                <label class="form-label" for="period">Bulan forecast</label>
                <select class="form-select" name="period" id="period">
                    <option value="">Semua bulan dalam rencana aktif</option>
                    @foreach ($periods as $period)
                        <option value="{{ $period->id }}" @selected(request('period') == $period->id)>
                            {{ $period->month->translatedFormat('F Y') }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="source">SOURCE</label>
                <select class="form-select" name="source" id="source">
                    <option value="">LOCAL & IMPORT</option>
                    @foreach (['LOCAL', 'IMPORT'] as $value)
                        <option value="{{ $value }}" @selected($source === $value)>{{ $value }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filter-grow">
                <label class="form-label" for="q">Cari BOM</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="ERP FG, material, customer, supplier, model BOM"
                />
            </div>
            <x-pagination :records="$rows" controls />
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('bom-conversion.index', []) }}">
                Reset filter
            </a>
        </form>
    </div>
    @if (!$planning)
        <div class="card">
            <x-empty-state
                icon="diagram-3"
                title="Belum ada rencana aktif"
                message="Import SO dan konfirmasi penyimpanannya untuk melihat BOM Conversion."
            />
        </div>
    @else
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="FG dari SO" :value="$summary['fg']" icon="box" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Material BOM" :value="$summary['materials']" icon="layers" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Baris konversi" :value="$rows->total()" icon="diagram-3" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Bulan forecast" :value="$selectedPeriods->count()" icon="calendar3" />
            </div>
        </div>
        @if ($coverage['unmatched']->isNotEmpty())
            <x-alert type="warning">
                <strong>{{ $coverage['unmatched']->count() }} ERP FG SO belum memiliki BOM aktif yang cocok.</strong>
                Lengkapi master BOM agar kebutuhan materialnya dapat ditampilkan: {{ $coverage['unmatched']->take(10)->join(', ') }}{{ $coverage['unmatched']->count() > 10 ? ' ...' : '' }}.
            </x-alert>
        @endif
        @if ($coverage['missing_period_ids'])
            <x-alert type="info">
                SO belum tersedia untuk bulan {{
                    $periods
                        ->whereIn('id', $coverage['missing_period_ids'])
                        ->map(fn($period) => $period->month->translatedFormat('F Y'))
                        ->join(', ')
                }}. Import dan konfirmasi SO untuk bulan tersebut.
            </x-alert>
        @endif
        <div class="card">
            <div class="card-header d-flex justify-content-between gap-3 flex-wrap">
                <span>Hasil konversi · {{ $planning->name }}</span>
                <span class="small text-secondary">Kebutuhan material = qty SO × USE, lalu × RASIO NG jika terisi dan bukan nol</span>
            </div>
            @if ($rows->count() || $columnFilters)
                <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $rows->total()]">
                    <x-table data-bom-conversion-table>
                        <thead>
                            <tr>
                                <th scope="col" data-column-filter-skip>No</th>
                                @foreach ($bomFields as $label => $field)
                                    <th data-column-filter-field="{{ $field }}" @class(['numeric' => in_array($field, ['snp', 'use', 'rasio_ng', 'price'], true)])>
                                        {{ $label }}
                                    </th>
                                @endforeach
                                @foreach ($selectedPeriods as $period)
                                    <th class="numeric" data-column-filter-field="month_{{ $period->id }}">{{ $period->month->format('M-y') }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php $bom = $row['bom']; @endphp
                                <tr>
                                    <td class="table-row-number" data-row-number>{{ $rows->firstItem() + $loop->index }}</td>
                                    @foreach ($bomFields as $field)
                                        <td
                                            @class([
                                                'numeric' => in_array($field, ['snp', 'use', 'rasio_ng', 'price'], true),
                                                'code' => in_array($field, ['part_no_fg', 'part_no_fg_erp', 'part_no_erp', 'part_no_old'], true),
                                                'wrap' => in_array($field, ['customer', 'model_name', 'supplier_raw', 'part_name', 'specification'], true)
                                            ])
                                        >
                                            @if ($field === 'price')
                                                <span data-column-value>{{ $bom->price === null ? '—' : 'Rp ' . \App\Models\BomMaster::formatPrice($bom->price) }}</span>
                                            @elseif ($field === 'snp')
                                                @integer($bom->snp)
                                            @elseif ($field === 'use')
                                                {{ \App\Models\BomMaster::formatUse($bom->use) }}
                                            @elseif ($field === 'rasio_ng')
                                                @number($bom->$field)
                                            @elseif (in_array($field, ['source', 'validasi_so'], true))
                                                <x-status-badge :status="$bom->$field" />
                                            @else
                                                {{ $bom->$field ?? '—' }}
                                            @endif
                                        </td>
                                    @endforeach
                                    @foreach ($selectedPeriods as $period)
                                        <td class="numeric fw-bold">
                                            @php
                                                $forecastValue = $row['months'][$period->id]['requirement'];
                                                $forecastIndicator = \App\Services\BomConversionService::forecastChange(
                                                    $forecastValue, $row['previous_months'][$period->id] ?? null,
                                                );
                                            @endphp
                                            <div class="d-flex flex-column align-items-end gap-1">
                                                <span data-column-value>{{ \App\Services\ImportCalculationFormula::formatInteger($forecastValue) }}</span>
                                                <span
                                                    class="d-inline-flex align-items-center gap-1 {{ $forecastIndicator['color'] }}"
                                                    style="font-size: 0.68rem; font-weight: 500"
                                                    data-forecast-change="{{ $forecastIndicator['direction'] }}"
                                                    title="{{ $forecastIndicator['description'] }}"
                                                    aria-label="{{ $forecastIndicator['accessible'] }}. {{ $forecastIndicator['description'] }}"
                                                >
                                                    @if ($forecastIndicator['symbol'])
                                                        <span aria-hidden="true" class="fw-bold">{{ $forecastIndicator['symbol'] }}</span>
                                                    @endif
                                                    <span>{{ $forecastIndicator['label'] }}</span>
                                                </span>
                                            </div>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                </x-table-column-filters>
                <x-pagination :records="$rows" detailed />
            @else
                <x-empty-state
                    icon="diagram-3"
                    title="Belum ada hasil konversi untuk pilihan ini"
                    message="Pastikan SO sudah dikonfirmasi, Erp No cocok dengan PART NO FG ERP di BOM aktif, dan filter sesuai data."
                />
            @endif
        </div>
        <div class="panel-note mt-3">
            Setiap baris mengikuti satu relasi material BOM. Qty SO dengan ERP FG yang sama dijumlahkan per bulan, lalu
            dikalikan USE. Kolom bulan langsung berisi kebutuhan material hasil konversi. Hasil memakai SO aktif dan
            master BOM terbaru; revisi otomatis tercermin di sini. Tanda — berarti data SO bulan tersebut belum
            tersedia. Tabel dan export Excel memakai 20 kolom BOM diikuti satu kolom hasil per bulan forecast.
            Panah dan persentase membandingkan SO sebelum penyimpanan terakhir pada bulan yang sama,
            menggunakan komposisi BOM saat ini. Arahkan kursor ke indikator untuk melihat nilai sebelumnya.
        </div>
    @endif
@endsection
