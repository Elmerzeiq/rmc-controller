@extends('layouts.app')
@section('title', 'Dashboard A3')
@section('content')
<section class="a3-dashboard-display" data-a3-display>
@php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
@php($formatInteger = [\App\Services\ImportCalculationFormula::class, 'formatInteger'])
<div
    class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 sticky-top bg-body py-2"
    data-a3-dashboard-autoscroll
    data-next-page-url="{{ $materials->nextPageUrl() ?? '' }}"
    data-first-page-url="{{ $materials->url(1) }}"
    data-current-page="{{ $materials->currentPage() }}"
>
    <h1 class="h4 mb-0">Dashboard A3</h1>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <button type="button" class="btn btn-outline-primary" data-a3-autoscroll-start>Mulai display TV</button>
        <button type="button" class="btn btn-outline-danger" data-a3-autoscroll-stop hidden>Jeda</button>
        <label class="d-flex align-items-center gap-2 small">Kecepatan
            <select class="form-select form-select-sm w-auto" data-a3-display-speed>
                <option value="20">Lambat</option>
                <option value="40" selected>Sedang</option>
                <option value="70">Cepat</option>
            </select>
        </label>
        <button type="button" class="btn btn-outline-secondary" data-a3-display-fullscreen hidden>Layar penuh</button>
        <button type="button" class="btn btn-outline-secondary" data-a3-display-exit hidden>Keluar mode TV</button>
        <span class="small text-secondary" data-a3-autoscroll-status role="status" aria-live="polite">Auto-scroll nonaktif.</span>
        <a href="{{ route('a3-report.index', ['warehouse' => $warehouseId]) }}" class="btn btn-outline-primary">A3 Report</a>
    </div>
</div>
<p class="text-secondary">
    On Hand aktual per {{ $today->format('d/m/Y') }} &middot;
    {{ $selectedWarehouse ? $selectedWarehouse->code.' - '.$selectedWarehouse->name : 'Semua gudang' }}.
    @if ($selectedWarehouse)
        <span class="d-block small">Status membandingkan stok gudang dengan MIN material. Day Life menggunakan forecast pemakaian material bulan ini, belum dibagi per gudang.</span>
    @endif
</p>
<form data-a3-display-filters method="GET" action="{{ route('dashboard-a3.index') }}" class="card card-body mb-3">
    @if ($columnFilters)
        <input type="hidden" name="filters" value="{{ json_encode($columnFilters) }}" />
    @endif
    <div class="d-flex flex-wrap gap-3 align-items-end">
        <div>
            <label for="dashboard-warehouse" class="form-label">Gudang</label>
            @if (auth()->user()->isWarehouseUser())
                <input type="hidden" name="warehouse" value="{{ $warehouseId }}" />
                <input id="dashboard-warehouse" class="form-control" value="{{ $selectedWarehouse?->code }} - {{ $selectedWarehouse?->name }}" disabled />
            @else
                <select id="dashboard-warehouse" name="warehouse" class="form-select">
                    <option value="">Semua gudang</option>
                    @foreach ($warehouses as $warehouse)
                        <option value="{{ $warehouse->id }}" @selected($warehouseId === $warehouse->id)>{{ $warehouse->code }} - {{ $warehouse->name }}</option>
                    @endforeach
                </select>
            @endif
        </div>
        <div>
            <label for="dashboard-source" class="form-label">SOURCE</label>
            <select id="dashboard-source" name="source" class="form-select">
                <option value="" @selected($source === null)>LOCAL &amp; IMPORT</option>
                @foreach (['IMPORT', 'LOCAL'] as $value)
                    <option value="{{ $value }}" @selected($source === $value)>{{ $value }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="dashboard-search" class="form-label">PART NO ERP</label>
            <input id="dashboard-search" name="q" value="{{ $search }}" maxlength="100" class="form-control" />
        </div>
        <x-pagination :records="$materials" controls />
        <button class="btn btn-primary" type="submit">Tampilkan</button>
    </div>
</form>
<div class="card mb-3 a3-dashboard-data-card">
            <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $materials->total()]">
        <div class="table-responsive a3-dashboard-table-scroll" data-a3-dashboard-scroll tabindex="0" role="region" aria-label="Data Dashboard A3">
            <table class="table table-sm align-middle">
                <thead><tr><th scope="col" data-column-filter-field="part_no_erp">Part No</th><th scope="col" data-column-filter-field="part_name">Part Name</th><th scope="col" data-column-filter-field="category">Kategori</th><th scope="col" data-column-filter-field="unit">Unit</th><th scope="col" data-column-filter-field="source">Source</th><th scope="col" class="text-end" data-column-filter-field="on_hand">Total On Hand</th><th scope="col" class="text-end" data-column-filter-field="minimum">MIN bulan ini</th><th scope="col" data-column-filter-field="status">Status</th><th scope="col" class="text-end" data-column-filter-field="day_life">Day Life</th></tr></thead>
                <tbody>
                @forelse ($dashboardRows as $item)
                    <tr>
                        <td>{{ $item['line']->part_no_erp }}</td>
                        <td>{{ $item['line']->part_name ?? '—' }}</td>
                        <td>{{ $categoryByMaterial->get($item['line']->material_key) ?: '-' }}</td>
                        <td>{{ $item['line']->unit ?? '—' }}</td>
                        <td>{{ $sourceByMaterial->get($item['line']->material_key) }}</td>
                        <td class="text-end">{{ $formatInteger($item['on_hand']) }}</td>
                        <td class="text-end">{{ $format($item['minimum']) }}</td>
                        <td>
                            {{ $item['status'] }}
                            @if ($item['day_life_display'] === null && $item['limitation'])
                                <div class="small text-secondary">{{ $item['limitation'] }}</div>
                            @endif
                        </td>
                        <td class="text-nowrap text-end">{{ $item['day_life_display'] ?? '—' }}</td>

                    </tr>
                @empty
                    <tr><td colspan="9">Tidak ada material A3 bulan ini yang sesuai filter. Pastikan laporan A3 bulan ini sudah tersedia.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        </x-table-column-filters>
    </div>
<x-pagination :records="$materials" />
</section>
@endsection
