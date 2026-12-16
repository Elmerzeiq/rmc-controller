@extends('layouts.app')
@section('title', 'Akumulasi Material')
@section('content')
    <x-page-header
        title="Akumulasi Material"
        section="Sales order"
        subtitle="Total kebutuhan material per bulan dari seluruh FG pada rencana aktif terpilih."
    >
        @if ($planning)
            <a
                class="btn btn-light"
                href="{{ route('bom-conversion.index', [...request()->only('period', 'source'), ]) }}"
            >
                <i class="bi bi-diagram-3"></i>
                BOM Conversion
            </a>
            <a
                class="btn btn-primary"
                href="{{ route('material-accumulation.index', [...request()->except('page'), 'export' => 1]) }}"
            >
                <i class="bi bi-download"></i>
                Export Excel
            </a>
        @endif
    </x-page-header>
    <div class="card mb-4">
        <form class="filter-bar border-0" method="GET" action="{{ route('material-accumulation.index') }}">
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
                <label class="form-label" for="q">PART NO ERP</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="Cari kode material ERP"
                />
            </div>
            <x-pagination :records="$rows" controls />
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a
                class="btn btn-light"
                href="{{ route('material-accumulation.index', []) }}"
            >
                Reset filter
            </a>
        </form>
    </div>
    @if (!$planning)
        <div class="card">
            <x-empty-state
                icon="collection"
                title="Belum ada rencana aktif"
                message="Import SO dan konfirmasi penyimpanannya untuk melihat akumulasi material."
            />
        </div>
    @else
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Material ERP" :value="$summary['materials']" icon="layers" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Kelompok material" :value="$summary['groups']" icon="collection" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Baris BOM dihitung" :value="$summary['bom_rows']" icon="diagram-3" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Bulan forecast" :value="$selectedPeriods->count()" icon="calendar3" />
            </div>
        </div>
        @if ($coverage['unmatched']->isNotEmpty())
            <x-alert type="warning">
                <strong>{{ $coverage['unmatched']->count() }} ERP FG SO belum memiliki BOM aktif yang cocok.</strong>
                Lengkapi master BOM untuk menghitung kebutuhan materialnya:
                {{ $coverage['unmatched']->take(10)->join(', ') }}{{ $coverage['unmatched']->count() > 10 ? ' ...' : '' }}.
            </x-alert>
        @endif
        @if ($coverage['missing_period_ids'])
            <x-alert type="info">
                SO belum tersedia untuk bulan {{
                    $periods
                        ->whereIn('id', $coverage['missing_period_ids'])
                        ->map(fn($period) => $period->month->translatedFormat('F Y'))
                        ->join(', ')
                }}.
            </x-alert>
        @endif
        <div class="card">
            <div class="card-header d-flex justify-content-between gap-3 flex-wrap">
                <span>Total kebutuhan material · {{ $planning->name }}</span>
                <span class="small text-secondary">Akumulasi per PART NO ERP, SOURCE, dan UNIT</span>
            </div>
            @if ($rows->count() || $columnFilters)
                <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $rows->total()]">
                    <x-table data-material-accumulation-table>
                        <thead>
                            <tr>
                                <th scope="col" data-column-filter-skip>No</th>
                                <th data-column-filter-field="part_no_erp">PART NO ERP</th>
                                <th data-column-filter-field="source">SOURCE</th>
                                <th data-column-filter-field="unit">UNIT</th>
                                <th class="numeric" data-column-filter-field="fg_count">Jumlah FG</th>
                                @foreach ($selectedPeriods as $period)
                                    <th class="numeric" data-column-filter-field="month_{{ $period->id }}">{{ $period->month->format('M-y') }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="table-row-number" data-row-number>{{ $rows->firstItem() + $loop->index }}</td>
                                    <td class="code fw-semibold">
                                        <a href="{{ route('bom-conversion.index', ['period' => request('period'), 'source' => $row['source'], 'q' => $row['part_no_erp']]) }}">
                                            {{ $row['part_no_erp'] }}
                                        </a>
                                    </td>
                                    <td><x-status-badge :status="$row['source']" /></td>
                                    <td>{{ $row['unit'] ?? '—' }}</td>
                                    <td class="numeric">{{ number_format($row['fg_count']) }}</td>
                                    @foreach ($selectedPeriods as $period)
                                        <td class="numeric fw-bold">
                                            @php
                                                $forecastValue = $row['months'][$period->id];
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
                    icon="collection"
                    title="Belum ada akumulasi material untuk pilihan ini"
                    message="Pastikan SO sudah dikonfirmasi, master BOM aktif cocok, dan filter sesuai data."
                />
            @endif
        </div>
        <div class="panel-note mt-3">
            Hasil BOM Conversion dari seluruh FG dijumlahkan per PART NO ERP pada setiap bulan.
            SOURCE dan UNIT yang berbeda tetap dipisahkan. Klik kode material untuk melihat rincian BOM Conversion.
            Tanda — berarti belum ada data pada bulan tersebut; qty nol tetap ditampilkan sebagai nol.
            Panah dan persentase membandingkan SO sebelum penyimpanan terakhir pada bulan yang sama,
            menggunakan komposisi BOM saat ini. Arahkan kursor ke indikator untuk melihat nilai sebelumnya.
        </div>
    @endif
@endsection
