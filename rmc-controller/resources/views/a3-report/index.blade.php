@extends('layouts.app')
@section('title', 'A3 Report')
@section('content')
    @php
        $format = [\App\Services\ImportCalculationFormula::class, 'format'];
        $formatPercent = static function (string $value): string {
            $formatted = number_format((float) $value, 2, '.', ',');

            return rtrim(rtrim($formatted, '0'), '.').'%';
        };
        $formatInteger = static function (?string $value) use ($format): string {
            if ($value === null) {
                return $format(null);
            }

            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            if (($fraction[0] ?? '0') >= '5') {
                $whole = str_starts_with($whole, '-') ? bcsub($whole, '1', 0) : bcadd($whole, '1', 0);
            }
            if (bccomp($whole, '0', 0) === 0) {
                $whole = '0';
            }

            return $format($whole);
        };
        $controls = collect($controlOptions)
            ->filter(fn ($label, $type) => ! array_key_exists('control', $columnFilters) || in_array($type, $selectedControls, true))
            ->map(fn ($label, $type) => ['type' => $type, 'label' => $label])
            ->values()->all();
    @endphp
    <form method="GET" action="{{ route('a3-report.index') }}" class="card mb-3 a3-report-filter-card">
        <div class="card-body a3-report-filter-bar">
            @if ($columnFilters)
                <input type="hidden" name="filters" value="{{ json_encode($columnFilters) }}" />
            @endif
            <div class="a3-report-filter-fields">
                <div>
                    <label class="form-label" for="date_from">Tanggal dari</label>
                    <input class="form-control" type="date" name="date_from" id="date_from" value="{{ $dateFrom }}"
                        min="{{ $periods->first()?->month->startOfMonth()->format('Y-m-d') }}" max="{{ $periods->last()?->month->endOfMonth()->format('Y-m-d') }}"
                        @disabled(! $period) required />
                </div>
                <div>
                    <label class="form-label" for="date_to">Tanggal sampai</label>
                    <input class="form-control" type="date" name="date_to" id="date_to" value="{{ $dateTo }}"
                        min="{{ $dateFrom }}" max="{{ $periods->last()?->month->endOfMonth()->format('Y-m-d') }}"
                        @disabled(! $period) required />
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
                <div>
                    <label class="form-label" for="warehouse">Gudang</label>
                    @if (auth()->user()->isWarehouseUser())
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                        <input class="form-control" value="{{ $selectedWarehouse?->code }} · {{ $selectedWarehouse?->name }}" disabled />
                    @else
                        <select class="form-select" name="warehouse" id="warehouse">
                            <option value="">Final Stock · Semua gudang</option>
                            @foreach ($warehouses as $warehouse)
                                <option value="{{ $warehouse->id }}" @selected($warehouseId === $warehouse->id)>{{ $warehouse->code }} · {{ $warehouse->name }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <x-pagination :records="$rangeRows" controls />
                <button class="btn btn-primary a3-report-submit" type="submit" @disabled($periods->isEmpty())>
                    <i class="bi bi-search" aria-hidden="true"></i>Tampilkan
                </button>
            </div>
        </div>
    </form>
    @can('a3.manage')
        <div class="card mb-4 a3-report-actions-card">
            <div class="card-header a3-report-card-heading">
                <strong>Import dan kalender</strong>
                <span class="small text-secondary">Kelola data dan hari libur</span>
            </div>
            <div class="card-body">
                <div class="a3-report-action-buttons">
                    <a class="btn btn-outline-primary" data-a3-import-beginning href="{{ route('a3-report.stock-import.index', ['kind' => 'beginning', 'period' => $period?->id, 'source' => $source ?? '', 'warehouse_id' => $warehouseId]) }}">
                        <i class="bi bi-upload" aria-hidden="true"></i>Import Beginning
                    </a>
                    <a class="btn btn-outline-primary" data-a3-import-minimum href="{{ route('a3-report.stock-import.index', ['kind' => 'minimum', 'period' => $period?->id, 'source' => $source ?? '']) }}">
                        <i class="bi bi-upload" aria-hidden="true"></i>Import MIN / MAX
                    </a>
                    @can('admin')
                        <a class="btn btn-outline-primary" data-a3-import-overuse href="{{ route('a3-report.stock-import.index', ['kind' => 'overuse', 'period' => $period?->id, 'source' => $source ?? '']) }}">
                            <i class="bi bi-upload" aria-hidden="true"></i>Import Overuse
                        </a>
                    @endcan

                    <a class="btn btn-outline-primary" href="{{ route('a3-report.out-import.index', ['source' => $source ?? '', 'warehouse' => $warehouseId, 'date' => $period?->month->format('Y-m') === now()->format('Y-m') ? now()->format('Y-m-d') : $dateFrom]) }}">
                        <i class="bi bi-upload" aria-hidden="true"></i>Import Actual Out / Transfer
                    </a>
                    <a class="btn btn-outline-primary" href="{{ route('a3-report.schedule-import.index', ['warehouse' => $warehouseId, 'date' => $period?->month->format('Y-m') === now()->format('Y-m') ? now()->format('Y-m-d') : $dateFrom]) }}">
                        <i class="bi bi-calendar-check" aria-hidden="true"></i>Import Schedule Receipt
                    </a>
                    <a class="btn btn-outline-primary" href="{{ route('a3-report.actual-receipt-import.index', ['warehouse' => $warehouseId, 'date' => $period?->month->format('Y-m') === now()->format('Y-m') ? now()->format('Y-m-d') : $dateFrom]) }}">
                        <i class="bi bi-calendar-check" aria-hidden="true"></i>Import Actual Receipt
                    </a>
                    @if ($data)
                        <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#a3HolidayModal">
                            <i class="bi bi-calendar-plus" aria-hidden="true"></i>Tambah hari libur
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endcan
    <script>
        const dateFrom = document.getElementById('date_from');
        const dateTo = document.getElementById('date_to');
        const syncDateRange = () => {
            if (!dateFrom?.value || !dateTo) {
                return;
            }
            dateTo.min = dateFrom.value;
            if (!dateTo.value || dateTo.value < dateFrom.value) {
                dateTo.value = dateFrom.value;
            }
        };
        dateFrom?.addEventListener('change', syncDateRange);
        syncDateRange();
    </script>
    @if (! $period)
        <x-alert type="info">Belum ada bulan forecast. Tambahkan atau impor data SO terlebih dahulu melalui Calculation Material.</x-alert>
    @else
        

        @foreach ($reports as $monthData)
        <div data-a3-holidays-month="{{ $monthData['period']->month->format('Y-m') }}">

        @if ($monthData['holidays']->isNotEmpty())
            <div class="card mb-3">
                <div class="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
                    <strong>Hari libur custom:</strong>
                    @foreach ($monthData['holidays'] as $holiday)
                        <span class="badge text-bg-light border">
                            {{ $holiday->date->format('d-m') }} · {{ $holiday->name }}
                            @can('a3.manage')
                                <form method="POST" action="{{ route('a3-report.holidays.destroy', [$monthData['report'], $holiday, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}" class="d-inline">
                                    @csrf
                        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                                    @method('DELETE')
                                    <input type="hidden" name="revision" value="{{ $monthData['revision'] }}" />
                                    <input type="hidden" name="planning_revision" value="{{ $monthData['planning_revision'] }}" />
                                    <button class="btn btn-link btn-sm p-0 ms-1 text-danger" aria-label="Hapus hari libur {{ $holiday->name }}">
                                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @endcan
                        </span>
                    @endforeach
                </div>
            </div>
        @endif
        </div>
        @endforeach
        <div class="card a3-report-card">
            <div class="card-header">
                <strong>{{ $rangeRows->total() }} material aktif</strong>
                <span class="text-secondary ms-2">{{ $selectedWarehouse ? 'Stok '.$selectedWarehouse->code.' · '.$selectedWarehouse->name : 'Final Stock seluruh gudang' }}. Tanggal berlanjut antarbulan.</span>
                <a class="btn btn-outline-primary btn-sm ms-auto" data-a3-export href="{{ route('a3-report.export', [
                    'date_from' => $dateFrom, 'date_to' => $dateTo, 'source' => $source ?? '',
                    'warehouse' => $warehouseId, 'filters' => $columnFilters ? json_encode($columnFilters) : null,
                ]) }}"><i class="bi bi-download" aria-hidden="true"></i> Export Excel</a>
            </div>
            <details class="a3-column-picker" data-a3-column-picker>
                <summary>Atur kolom <span class="text-secondary ms-2" data-a3-column-summary aria-live="polite"></span></summary>
                <div class="a3-column-options">
                    @foreach ([0 => 'NO', 1 => 'BATAS OVERUSE', 2 => 'PART NO ERP', 3 => 'PART NO', 4 => 'DESCRIPTION', 5 => 'SNP', 6 => 'MIN', 7 => 'MAX', 8 => 'BEGINNING', 9 => 'STATUS', 10 => 'CONTROL', 11 => 'TOTAL BULAN'] as $columnKey => $columnLabel)
                        <label class="form-check-label">
                            <input class="form-check-input" type="checkbox" data-a3-column-toggle="{{ $columnKey }}" checked @disabled($columnKey === 2) />
                            {{ $columnLabel }}
                        </label>
                    @endforeach
                    <button class="btn btn-light btn-sm" type="button" data-a3-columns-hide-all>Sembunyikan kolom selain ERP</button>
                    <button class="btn btn-light btn-sm" type="button" data-a3-columns-reset disabled>Tampilkan semua</button>
                </div>
                <p class="form-text mb-0 mt-2">Hilangkan centang untuk menyembunyikan kolom. PART NO ERP tetap terlihat sebagai identitas material. Pilihan disimpan di browser ini.</p>
            </details>
            <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $rangeRows->total(), 'clearQueryParameters' => ['controls']]">
            <div class="a3-table-scroll" tabindex="0" aria-label="Tabel horizontal A3 Report">
                <table class="table table-bordered table-sm align-middle mb-0 a3-table">
                    <thead>
                        <tr style="height: 36px">
                            <th scope="col" rowspan="2" data-a3-freeze="0" data-column-filter-skip>NO</th>
                            <th scope="col" rowspan="2" data-a3-freeze="1" data-column-filter-skip>BATAS OVERUSE</th>
                            <th scope="col" rowspan="2" data-a3-freeze="2" data-column-filter-field="part_no_erp">PART NO ERP</th>
                            <th scope="col" rowspan="2" data-a3-freeze="3" data-column-filter-skip>PART NO</th>
                            <th scope="col" rowspan="2" data-a3-freeze="4" data-column-filter-skip>DESCRIPTION</th>
                            <th scope="col" rowspan="2" data-a3-freeze="5" data-column-filter-skip class="numeric">SNP</th>
                            <th scope="col" rowspan="2" data-a3-freeze="6" data-column-filter-skip class="numeric">MIN</th>
                            <th scope="col" rowspan="2" data-a3-freeze="7" data-column-filter-skip class="numeric">MAX</th>
                            <th scope="col" rowspan="2" data-a3-freeze="8" data-column-filter-skip class="numeric">BEGINNING</th>
                            <th scope="col" rowspan="2" data-a3-freeze="9" data-column-filter-skip class="a3-status-cell">STATUS</th>
                            <th scope="col" rowspan="2" data-a3-freeze="10" data-column-filter-field="control">CONTROL</th>
                            @foreach ($reports as $monthData)
                                <th scope="colgroup" data-column-filter-skip data-a3-month="{{ $monthData['period']->month->format('Y-m') }}"
                                    colspan="{{ count($monthData['dates']) + 1 }}">{{ $monthData['period']->month->translatedFormat('F Y') }}</th>
                            @endforeach
                        </tr>
                        <tr>
                            @foreach ($reports as $monthData)
                                <th scope="col" data-column-filter-skip class="numeric" style="top: 36px" @if ($loop->first) data-a3-freeze="11" @endif
                                    data-a3-total-month="{{ $monthData['period']->month->format('Y-m') }}" title="Total seluruh bulan laporan">TOTAL BULAN</th>
                                @foreach ($monthData['dates'] as $date)
                                    @php $dayStatus = $monthData['calendar'][$date->format('Y-m-d')]; @endphp
                                    <th scope="col" data-column-filter-skip style="top: 36px"
                                        data-a3-month="{{ $monthData['period']->month->format('Y-m') }}" data-date="{{ $date->format('Y-m-d') }}"
                                        @class(['text-center', 'a3-day-heading', 'a3-day-working' => $dayStatus['is_working'], 'a3-day-holiday' => ! $dayStatus['is_working']])
                                        title="{{ $date->translatedFormat('l, d F Y') }} · {{ $dayStatus['name'] ?? 'Hari kerja' }}">
                                        {{ $date->format('d') }}<small>{{ $date->format('D') }}</small>
                                    </th>
                                @endforeach
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rangeRows as $index => $rangeRow)
                            @php
                                $identityLine = $rangeRow['line'];
                                $partNumbers = $rangeRow['source']['metadata']['part_no_old'] ?? [];
                            @endphp
                            @foreach ($controls as $controlIndex => $control)
                                @php $type = $control['type']; @endphp
                                <tr @class(['a3-material-start' => $controlIndex === 0]) data-material-key="{{ $rangeRow['source']['material_key'] }}"
                                    data-control="{{ $type }}" data-material-source="{{ $rangeRow['source']['source'] }}">
                                    @if ($controlIndex === 0)
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="0" class="text-center">{{ $rangeRows->firstItem() + $index }}</td>
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="1" class="a3-static-cell">
                                            @foreach ($reports as $monthData)
                                                @php $monthRow = $rangeRow['months'][$monthData['period']->month->format('Y-m')] ?? null; @endphp
                                                <div class="mb-1">
                                                    @if ($reports->count() > 1)<small class="d-block text-secondary">{{ $monthData['period']->month->format('M-Y') }}</small>@endif
                                                    {{ $monthRow ? $formatPercent($monthRow['line']->overuseTolerancePercent()) : '—' }}
                                                </div>
                                            @endforeach
                                        </td>
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="2" class="code fw-semibold a3-static-cell a3-part-erp">{{ $identityLine->part_no_erp }}</td>
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="3" class="code a3-static-cell">{{ $partNumbers ? implode(' / ', $partNumbers) : '—' }}</td>
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="4" class="wrap a3-static-cell">
                                            {{ $identityLine->part_name ?: '—' }}
                                            <small class="d-block text-secondary">{{ $identityLine->unit ?: 'Tanpa UNIT' }} · {{ $rangeRow['source']['source'] }}</small>
                                            @foreach ($reports as $monthData)
                                                @php $monthRow = $rangeRow['months'][$monthData['period']->month->format('Y-m')] ?? null; @endphp
                                                @if ($monthRow)
                                                    <small class="d-block text-secondary">
                                                        @if ($reports->count() > 1){{ $monthData['period']->month->format('M-Y') }} · @endif
                                                        Plan production: {{ $monthRow['line']->plan_production }} · Forecast usage: {{ $formatInteger($monthRow['line']->forecast_usage) }}
                                                    </small>
                                                @endif
                                            @endforeach
                                        </td>
                                        @foreach (['snp', 'minimum_stock', 'maximum_stock', 'beginning_stock'] as $field)
                                            <td rowspan="{{ count($controls) }}" data-a3-freeze="{{ 5 + $loop->index }}" class="numeric a3-static-cell">
                                                @foreach ($reports as $monthData)
                                                    @php $monthRow = $rangeRow['months'][$monthData['period']->month->format('Y-m')] ?? null; @endphp
                                                    <div class="mb-1" data-a3-setting-month="{{ $monthData['period']->month->format('Y-m') }}" data-a3-setting-field="{{ $field }}">
                                                        @if ($reports->count() > 1)<small class="d-block text-secondary">{{ $monthData['period']->month->format('M-Y') }}</small>@endif
                                                        {{ $formatInteger($monthRow ? ($field === 'beginning_stock' && $warehouseId !== null ? $monthRow['warehouse_stock']?->beginning_stock : $monthRow['line']->$field) : null) }}
                                                    </div>
                                                @endforeach
                                            </td>
                                        @endforeach
                                        <td rowspan="{{ count($controls) }}" data-a3-freeze="9" class="a3-static-cell a3-status-cell">
                                            @foreach ($reports as $monthData)
                                                @php
                                                    $monthRow = $rangeRow['months'][$monthData['period']->month->format('Y-m')] ?? null;
                                                    $statusClass = match ($monthRow['status'] ?? 'empty') {
                                                        'low' => 'a3-stock-low', 'near' => 'a3-stock-near', 'ok' => 'a3-stock-ok', default => 'a3-stock-empty',
                                                    };
                                                @endphp
                                                @if ($monthRow)
                                                    <div class="mb-2 a3-status-actions">
                                                        @if ($reports->count() > 1)<small class="d-block text-secondary">{{ $monthData['period']->month->format('M-Y') }}</small>@endif
                                                        <span class="a3-stock-indicator {{ $statusClass }}">{{ $monthRow['status'] === 'empty' ? 'Belum diatur' : ucfirst($monthRow['status']) }}</span>
                                                        @can('a3.manage')
                                                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                                                data-bs-toggle="modal" data-bs-target="#a3MaterialModal"
                                                                data-action="{{ route('a3-report.material-settings', [$monthData['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'warehouse' => $warehouseId, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}"
                                                                data-revision="{{ $monthData['revision'] }}" data-planning-revision="{{ $monthData['planning_revision'] }}"
                                                                data-line-id="{{ $monthRow['line']->id }}" data-address="{{ $monthRow['line']->overuseTolerancePercent() }}"
                                                                data-minimum="{{ $monthRow['line']->minimum_stock }}" data-maximum="{{ $monthRow['line']->maximum_stock }}"
                                                                data-beginning="{{ $monthRow['warehouse_stock']?->beginning_stock }}" data-can-set-beginning="{{ $monthRow['can_set_beginning'] ? '1' : '0' }}">
                                                                <i class="bi bi-pencil" aria-hidden="true"></i>Atur
                                                            </button>
                                                        @endcan
                                                    </div>
                                                @endif
                                            @endforeach
                                        </td>
                                    @endif
                                    <th scope="row" data-a3-freeze="10" class="a3-control-label">{{ $control['label'] }}</th>
                                    @foreach ($reports as $monthData)
                                        @php
                                            $monthKey = $monthData['period']->month->format('Y-m');
                                            $row = $rangeRow['months'][$monthKey] ?? null;
                                            $line = $row['line'] ?? $identityLine;
                                            $total = $row['totals'][$type] ?? null;
                                        @endphp
                                        <td class="numeric fw-semibold" @if ($loop->first) data-a3-freeze="11" @endif data-a3-total-month="{{ $monthKey }}">
                                            {{ $formatInteger($total) }}
                                        </td>
                                        @foreach ($monthData['dates'] as $date)
                                        
                                        @php
    $dateKey = $date->format('Y-m-d');
    $day = $row['daily'][$dateKey] ?? null;
    $dayStatus = $monthData['calendar'][$dateKey];
    $entry = $day['entries'][$type] ?? null;
    $value = $day[$type] ?? null;
    $isEditable = $warehouseId !== null
        && $row !== null
        && in_array($type, ['schedule_receipt', 'actual_receipt', 'actual_out'], true)
        && (
            $dayStatus['is_working']
            || (
                in_array($type, ['schedule_receipt', 'actual_receipt'], true)
                && ! $dayStatus['is_holiday']
            )
        );
    $isTransferEditable = $warehouseId !== null
        && $row !== null
        && $dayStatus['is_working']
        && $type === 'transfer_out';

    $dailyStockClass = '';
    $overuseClass = '';

    if (
        $type === 'actual_stock'
        && $day !== null
        && $day['actual_stock'] !== null
        && $line->minimum_stock !== null
    ) {
        $stockBuffer = $line->snp !== null
            && bccomp($line->snp, '0', 6) > 0
                ? $line->snp
                : '0';

        $dailyStockClass = bccomp(
            $day['actual_stock'],
            $line->minimum_stock,
            6
        ) <= 0
            ? 'a3-stock-low'
            : (
                bccomp(
                    $day['actual_stock'],
                    bcadd($line->minimum_stock, $stockBuffer, 6),
                    6
                ) <= 0
                    ? 'a3-stock-near'
                    : ''
            );
    }

    if (
        $type === 'actual_out'
        && $day !== null
        && $value !== null
    ) {
        $planUse = $day['plan_use'] ?? null;

        if ($planUse !== null) {
            $tolerance = $line->overuseTolerancePercent();

            $limit = bcadd(
                $planUse,
                bcdiv(
                    bcmul($planUse, $tolerance, 8),
                    '100',
                    6
                ),
                6
            );

            if (bccomp($value, $limit, 6) > 0) {
                $overuseClass = 'a3-overuse';
            }
        }
    }
@endphp
<td
    data-a3-month="{{ $monthKey }}"
    data-date="{{ $dateKey }}"
    @class([
        'numeric',
        'a3-day-cell',
        'a3-day-working' => $dayStatus['is_working'],
        'a3-day-holiday' => ! $dayStatus['is_working'],
        $dailyStockClass,
        $overuseClass,
    ])
>
                                            @if ($isTransferEditable)
                                                @can('a3.manage')
                                                    <button type="button" class="a3-value-button" data-bs-toggle="modal" data-bs-target="#a3TransferModal"
                                                        data-action="{{ route('a3-report.warehouse-transfers', [$monthData['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'warehouse' => $warehouseId, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}"
                                                        data-revision="{{ $monthData['revision'] }}" data-planning-revision="{{ $monthData['planning_revision'] }}"
                                                        data-line-id="{{ $line->id }}" data-date="{{ $dateKey }}">{{ $formatInteger($value) }}</button>
                                                @else
                                                    {{ $formatInteger($value) }}
                                                @endcan
                                            @elseif ($isEditable)
                                                @can('a3.manage')
                                                    <button type="button" class="a3-value-button" data-bs-toggle="modal" data-bs-target="#a3DailyModal"
                                                        data-action="{{ route('a3-report.daily-values', [$monthData['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'warehouse' => $warehouseId, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}"
                                                        data-revision="{{ $monthData['revision'] }}" data-planning-revision="{{ $monthData['planning_revision'] }}"
                                                        data-line-id="{{ $line->id }}" data-date="{{ $dateKey }}" data-type="{{ $type }}"
                                                        data-label="{{ $control['label'] }}" data-quantity="{{ $entry?->quantity ?? '0' }}"
                                                        data-reference="{{ $entry?->reference }}" data-notes="{{ $entry?->notes }}">
                                                        {{ $formatInteger($value) }}
                                                    </button>
                                                @else
                                                    {{ $formatInteger($value) }}
                                                @endcan
                                            @else
                                                {{ $formatInteger($value) }}
                                            @endif
                                        </td>
                                        @endforeach
                                    @endforeach
                                </tr>
                            @endforeach
                        @empty
                            @unless ($columnFilters)
                                <tr>
                                    <td colspan="{{ 11 + $reports->count() + $rangeSummary['dates'] }}" data-a3-empty-columns class="p-0">
                                        <x-empty-state icon="box-seam" title="Belum ada material aktif sesuai SOURCE" message="Aktifkan material dengan SOURCE yang dipilih pada BOM untuk menampilkan A3 Report." />
                                    </td>
                                </tr>
                            @endunless
                        @endforelse
                    </tbody>
                </table>
            </div>
            </x-table-column-filters>
            <x-pagination :records="$rangeRows" detailed />
        </div>
        @can('a3.manage')
            <script type="application/json" id="a3-report-contexts">@json($reportContexts)</script>
            <div class="modal fade" id="a3DailyModal" tabindex="-1" aria-labelledby="a3DailyTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.daily-values', [$data['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <input type="hidden" name="line_id" />
                        <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" />
                        <input type="hidden" name="date" />
                        <input type="hidden" name="type" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3DailyTitle">Input transaksi harian</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-secondary" data-a3-daily-context></p>
                            <x-form.input name="quantity" label="Jumlah" inputmode="numeric" pattern="[0-9,]*" maxlength="21" required />
                            <x-form.input name="reference" label="Referensi" maxlength="100" />
                            <label class="form-label mt-3" for="a3-notes">Keterangan</label>
                            <textarea class="form-control" name="notes" id="a3-notes" rows="2" maxlength="2000"></textarea>
                            <div class="form-text">Semua input jumlah A3 harus berupa bilangan bulat. Nilai tersimpan dan hasil perhitungan tetap presisi, sedangkan angka di laporan dibulatkan ke bilangan terdekat. Schedule Receipt dan Actual Receipt dapat diisi pada Sabtu/Minggu; Actual Out hanya pada hari kerja. Jumlah nol dapat digunakan untuk mengosongkan nilai harian.</div>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan</button>
                        </div>
                    </form>
                </div>
            </div>
            @if ($selectedWarehouse)
            <div class="modal fade" id="a3TransferModal" tabindex="-1" aria-labelledby="a3TransferTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.warehouse-transfers', [$data['report'], 'warehouse' => $warehouseId]) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <input type="hidden" name="line_id" />
                        <input type="hidden" name="date" />
                        <input type="hidden" name="from_warehouse_id" value="{{ $warehouseId }}" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3TransferTitle">Transfer antar-gudang</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-secondary" data-a3-transfer-context></p>
                            <x-form.select name="to_warehouse_id" label="Gudang tujuan"
                                :options="$warehouses->where('id', '!=', $warehouseId)->mapWithKeys(fn ($warehouse) => [$warehouse->id => $warehouse->code . ' · ' . $warehouse->name])->all()"
                                required />
                            <x-form.input name="quantity" type="text" pattern="[0-9]{1,14}" maxlength="14" data-transfer-integer label="Jumlah transfer" inputmode="numeric" help="Isi bilangan bulat lebih dari nol, tanpa titik atau koma." required />
                            <x-form.input name="reference" label="Referensi" maxlength="100" />
                            <label class="form-label mt-3" for="a3-transfer-notes">Keterangan</label>
                            <textarea class="form-control" name="notes" id="a3-transfer-notes" rows="2" maxlength="2000"></textarea>
                            <div class="form-text">Transfer mengurangi gudang asal dan menambah gudang tujuan tanpa mengubah Final Stock.</div>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan transfer</button>
                        </div>
                    </form>
                </div>
            </div>
            @endif
            <div class="modal fade" id="a3MaterialModal" tabindex="-1" aria-labelledby="a3MaterialTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.material-settings', [$data['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <input type="hidden" name="line_id" />
                        <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3MaterialTitle">Pengaturan material A3</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            @can('admin')
                                <x-form.input name="address" label="Batas overuse (%)" inputmode="decimal" maxlength="9" />
                                <p class="form-text mb-3">Kosong menggunakan batas default {{ $formatPercent((string) config('rmc.a3_overuse_default_percent', 0)) }}. Address lama yang bukan angka akan dianggap belum diatur.</p>
                            @else
                                <div class="mb-3">
                                    <span class="form-label d-block">Batas overuse (%)</span>
                                    <p class="form-control-plaintext mb-0" data-a3-overuse-value></p>
                                    <p class="form-text">Hanya Admin yang dapat mengubah batas overuse.</p>
                                </div>
                            @endcan
                            <x-form.input name="maximum_stock" type="number" step="1" min="0" label="Maximum stock (MAX)" inputmode="numeric" />
                            <p class="form-text mt-3 mb-0">Beginning dan nilai MIN / MAX diisi melalui menu import pada A3 Report.</p>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan pengaturan</button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="modal fade" id="a3HolidayModal" tabindex="-1" aria-labelledby="a3HolidayTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.holidays.store', [$data['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo, 'warehouse' => $warehouseId, 'controls' => $selectedControls, 'filters' => $columnFilters ? json_encode($columnFilters) : null, 'page' => $rangeRows->currentPage(), 'per_page' => $rangeRows->perPage()]) }}">
                        @csrf
                        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
                        <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3HolidayTitle">Tambah hari libur custom</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <x-form.input name="date" type="date" label="Tanggal" :value="$dateFrom" :min="$reports->first()['period']->month->startOfMonth()->format('Y-m-d')" :max="$reports->last()['period']->month->endOfMonth()->format('Y-m-d')" required />
                            <x-form.input name="name" label="Nama hari libur" maxlength="100" required />
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan hari libur</button>
                        </div>
                    </form>
                </div>
            </div>
            <script>
                document.addEventListener('DOMContentLoaded', () => {
                    const setReportContext = (form, context) => {
                        form.action = context.action;
                        form.elements.revision.value = context.revision;
                        form.elements.planning_revision.value = context.planningRevision;
                    };
                    const reportContexts = JSON.parse(document.getElementById('a3-report-contexts').textContent);
                    const holidayModal = document.getElementById('a3HolidayModal');
                    const holidayForm = holidayModal?.querySelector('form');
                    const syncHolidayReport = () => {
                        const context = reportContexts[holidayForm.elements.date.value.slice(0, 7)];
                        holidayForm.querySelector('[type="submit"]').disabled = !context;
                        if (context) setReportContext(holidayForm, context);
                    };
                    holidayForm?.elements.date.addEventListener('change', syncHolidayReport);
                    holidayModal?.addEventListener('show.bs.modal', syncHolidayReport);
                    const integerQuantity = (value) => {
                        const [whole, fraction = ''] = String(value ?? '').split('.');
                        let integer = whole.replace(/\D/g, '').replace(/^0+(?=\d)/, '') || '0';
                        if ((fraction[0] ?? '0') >= '5') {
                            const digits = integer.split('').map(Number);
                            let index = digits.length - 1;
                            while (index >= 0 && digits[index] === 9) {
                                digits[index] = 0;
                                index--;
                            }
                            if (index < 0) {
                                digits.unshift(1);
                            } else {
                                digits[index]++;
                            }
                            integer = digits.join('');
                        }

                        return integer;
                    };
                    const formatIntegerQuantity = (value) => {
                        return integerQuantity(value).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
                    };
                    document.getElementById('a3DailyModal')?.addEventListener('show.bs.modal', (event) => {
                        const button = event.relatedTarget;
                        const form = event.target.querySelector('form');
                        setReportContext(form, button.dataset);
                        form.elements.line_id.value = button.dataset.lineId;
                        form.elements.date.value = button.dataset.date;
                        form.elements.type.value = button.dataset.type;
                        const quantity = form.elements.quantity;
                        quantity.setAttribute('inputmode', 'numeric');
                        quantity.setAttribute('pattern', '[0-9,]*');
                        quantity.setCustomValidity('');
                        const originalQuantity = button.dataset.quantity ?? '0';
                        quantity.value = formatIntegerQuantity(originalQuantity);
                        quantity.dataset.original = originalQuantity;
                        quantity.dataset.initialDisplay = quantity.value;
                        quantity.dataset.edited = '0';
                        form.elements.reference.value = button.dataset.reference ?? '';
                        form.elements.notes.value = button.dataset.notes ?? '';
                        event.target.querySelector('[data-a3-daily-context]').textContent =
                            `${button.dataset.label} · ${button.dataset.date}`;
                    });
                    const quantity = document.querySelector('#a3DailyModal [name="quantity"]');
                    quantity?.addEventListener('keydown', (event) => {
                        if (event.key === ',' || event.key === '.') {
                            event.preventDefault();
                        }
                    });
                    quantity?.addEventListener('paste', (event) => {
                        event.preventDefault();
                        const pasted = event.clipboardData.getData('text').trim();
                        if (!/^(?:\d{1,14}|\d{1,3}(?:,\d{3})+)$/.test(pasted)) {
                            return;
                        }
                        quantity.setRangeText(pasted.replace(/,/g, ''), quantity.selectionStart, quantity.selectionEnd, 'end');
                        quantity.dispatchEvent(new Event('input', { bubbles: true }));
                    });
                    quantity?.addEventListener('input', () => {
                        quantity.dataset.edited = '1';
                        const caret = quantity.selectionStart ?? quantity.value.length;
                        if (quantity.value.includes('.')) {
                            quantity.setCustomValidity('Jumlah harus berupa bilangan bulat.');
                            return;
                        }
                        quantity.setCustomValidity('');
                        const digitsBeforeCaret = quantity.value.slice(0, caret).replace(/\D/g, '').length;
                        const integer = quantity.value.replace(/\D/g, '').replace(/^0+(?=\d)/, '').slice(0, 14) || '0';
                        quantity.value = integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

                        let nextCaret = 0;
                        let digitsSeen = 0;
                        while (nextCaret < quantity.value.length && digitsSeen < digitsBeforeCaret) {
                            if (/\d/.test(quantity.value[nextCaret])) {
                                digitsSeen++;
                            }
                            nextCaret++;
                        }
                        quantity.setSelectionRange(nextCaret, nextCaret);
                    });
                    quantity?.form.addEventListener('submit', () => {
                        if (quantity.dataset.edited !== '1') {
                            quantity.value = quantity.dataset.original;
                            return;
                        }
                        quantity.value = quantity.value.replace(/\D/g, '');
                    });
                    document.getElementById('a3TransferModal')?.addEventListener('show.bs.modal', (event) => {
                        const button = event.relatedTarget;
                        const form = event.target.querySelector('form');
                        setReportContext(form, button.dataset);
                        form.elements.line_id.value = button.dataset.lineId;
                        form.elements.date.value = button.dataset.date;
                        form.elements.quantity.value = '';
                        form.elements.reference.value = '';
                        form.elements.notes.value = '';
                        event.target.querySelector('[data-a3-transfer-context]').textContent =
                            `{{ $selectedWarehouse?->code }} → gudang tujuan · ${button.dataset.date}`;
                    });
                    document.getElementById('a3MaterialModal')?.addEventListener('show.bs.modal', (event) => {
                        const button = event.relatedTarget;
                        const form = event.target.querySelector('form');
                        setReportContext(form, button.dataset);
                        form.elements.line_id.value = button.dataset.lineId;
                        const maximum = form.elements.maximum_stock;
                        maximum.value = button.dataset.maximum === '' ? '' : integerQuantity(button.dataset.maximum ?? '');
                        maximum.dataset.original = button.dataset.maximum ?? '';
                        maximum.dataset.edited = '0';
                        if (form.elements.address) form.elements.address.value = button.dataset.address ?? '';
                        const overuseValue = event.target.querySelector('[data-a3-overuse-value]');
                        if (overuseValue) {
                            overuseValue.textContent = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 })
                                .format(Number(button.dataset.address ?? 0)) + '%';
                        }
                    });
                    const maximum = document.querySelector('#a3MaterialModal [name="maximum_stock"]');
                    maximum?.addEventListener('input', () => {
                        maximum.dataset.edited = '1';
                    });
                    maximum?.form.addEventListener('submit', () => {
                        if (maximum.dataset.edited !== '1') {
                            maximum.value = maximum.dataset.original;
                        }
                    });
                });
            </script>
        @endcan
    @endif
@endsection
