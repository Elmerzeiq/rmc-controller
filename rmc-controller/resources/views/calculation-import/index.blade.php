@extends('layouts.app')
@section('title', 'Calculation Material')
@section('content')
    @php
        $format = [\App\Services\ImportCalculationFormula::class, 'format'];
        $detailFields = ['part_no_old', 'specification', 'status', 'supplier_raw', 'category', 'price'];
        $columnFields = array_values($columns);
    @endphp
    <x-page-header section="Perencanaan" title="Calculation Material" subtitle="Pantau plan pembelian, forecast, dan posisi stok material LOCAL dan IMPORT setiap bulan.">
        <a class="btn btn-outline-primary" href="{{ route('calculation-import.index', [...$query, 'export' => 1]) }}">
            <i class="bi bi-download" aria-hidden="true"></i>Export Excel
        </a>
        @can('import.manage')
            @if ($period)
                @foreach ($source ? [$source] : ['IMPORT', 'LOCAL'] as $closingSource)
                    <a class="btn btn-outline-primary" href="{{ route('calculation-import.closing.index', ['period' => $period->id, 'source' => $closingSource]) }}">
                        <i class="bi bi-calendar-check" aria-hidden="true"></i>Tutup bulan {{ $closingSource }}
                    </a>
                @endforeach
            @endif
            <a class="btn btn-primary" href="{{ route('calculation-import.opening.create', ['period' => $period?->id, 'source' => $source ?? '']) }}" data-import-opening-stock>
                <i class="bi bi-upload" aria-hidden="true"></i>Import stok awal
            </a>
            <a class="btn btn-primary" href="{{ route('calculation-import.create', ['period' => $period?->id, 'source' => $source ?? '']) }}" data-input-stock-level>
                <i class="bi bi-sliders" aria-hidden="true"></i>Import level stok
            </a>
        @endcan
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" class="filter-bar border-0" action="{{ route('calculation-import.index') }}">
            @if ($columnFilters)
                <input type="hidden" name="filters" value="{{ json_encode($columnFilters) }}" />
            @endif
            <div>
                <label class="form-label" for="period">Bulan awal perhitungan</label>
                <select class="form-select" name="period" id="period" @disabled($periods->isEmpty())>
                    @if ($periods->isNotEmpty())
                        <option value="all" @selected($allMonths)>Semua bulan</option>
                    @endif
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected(! $allMonths && $period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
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
            <div class="filter-grow">
                <label class="form-label" for="q">Cari material</label>
                <input class="form-control" type="search" id="q" name="q" value="{{ request('q') }}" maxlength="255"
                    placeholder="Part no ERP/customer, nama, supplier, kategori, atau unit" />
            </div>
            <x-pagination :records="$rows" controls />
            <button class="btn btn-primary" type="submit"><i class="bi bi-search" aria-hidden="true"></i>Tampilkan</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $allMonths ? 'all' : $period?->id, 'source' => $source ?? '']) }}">Reset</a>
        </form>
    </div>
    @can('import.manage')
        <details class="card mb-3">
            <summary class="card-body py-2 small">Batas peringatan Level Stock: <strong>{{ $format($warningLevel) }}</strong> · Ubah pengaturan</summary>
            <form method="POST" action="{{ route('calculation-import.warning-level') }}" class="card-body pt-0">
                @csrf
                <div class="d-flex align-items-end flex-wrap gap-3">
                    <div>
                        <label class="form-label" for="warning_level">Batas peringatan Level Stock</label>
                        <input class="form-control" name="warning_level" id="warning_level" inputmode="decimal" maxlength="13"
                            value="{{ old('warning_level', str_replace('.', ',', rtrim(rtrim($warningLevel, '0'), '.'))) }}" required aria-describedby="warning-level-help" />
                    </div>
                    <button class="btn btn-primary" type="submit">Simpan batas</button>
                </div>
                <p class="form-text mb-0" id="warning-level-help">Level Stock proyeksi pada atau di bawah batas ini ditandai merah. Berlaku untuk semua material LOCAL dan IMPORT serta notifikasinya. Contoh: 0.8. Target perhitungan PO tetap diatur per material.</p>
            </form>
        </details>
    @else
        <p class="small text-secondary">Batas peringatan Level Stock: {{ $format($warningLevel) }}.</p>
    @endcan
    @if (! $period)
        <x-alert type="info">Input atau import SO untuk menambahkan bulan forecast. Material sesuai SOURCE tetap tampil di bawah.</x-alert>
    @endif
    <div class="card ci-report" data-import-calculation-report>
        <div class="ci-report-toolbar">
            <div>
                <h2>Proyeksi material</h2>
                <p>Pilih kolom yang ditampilkan dan lihat rincian material.</p>
            </div>
        </div>
        <details class="a3-column-picker ci-column-picker" data-ci-column-picker>
            <summary>Atur kolom <span class="text-secondary ms-2" data-ci-column-summary aria-live="polite"></span></summary>
            <div class="a3-column-options">
                @foreach ($columns as $columnLabel => $columnField)
                    @php
                        $columnIndex = array_search($columnField, $columnFields, true);
                    @endphp
                    <label>
                        <input
                            class="form-check-input"
                            type="checkbox"
                            data-ci-column-toggle="{{ $columnIndex }}"
                            checked
                            @disabled($columnField === 'part_no_erp')
                        />
                        {{ $columnLabel }}
                    </label>
                @endforeach
                <button class="btn btn-light btn-sm" type="button" data-ci-columns-hide-all>Sembunyikan kolom selain ERP</button>
                <button class="btn btn-light btn-sm" type="button" data-ci-columns-reset disabled>Tampilkan semua</button>
            </div>
        </details>
        <x-table-column-filters :enabled="$rows->isNotEmpty() || $columnFilters" :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $rows->total(), 'realtime' => true]">
        <x-table class="ci-table-scroll" data-calculation-import-table id="ci-table" tabindex="0" aria-label="Proyeksi material per SOURCE dan bulan">
            <thead>
                <tr>
                    @foreach ($columns as $label => $field)
                        @php
                            $columnIndex = array_search($field, $columnFields, true);
                        @endphp
                        <th
                            scope="col"
                            rowspan="2"
                            data-ci-column="{{ $columnIndex }}"
                            data-ci-freeze="{{ $columnIndex }}"
                            data-column-filter-field="{{ $field }}"
                            @class([
                            'numeric' => in_array($field, ['snp', 'price'], true),
                            'ci-material' => $field === 'part_no_erp',
                            'ci-detail' => in_array($field, $detailFields, true),
                        ])>{{ $label }}</th>
                    @endforeach
                    @foreach ($projectionPeriods as $projectionPeriod)
                        <th scope="colgroup" data-column-filter-skip colspan="{{ count($monthColumns) }}" class="ci-month-title ci-tone-{{ $loop->index % 3 }}">{{ $projectionPeriod?->month->format('M-Y') ?? 'BULAN FORECAST' }}</th>
                    @endforeach
                    <th scope="col" data-column-filter-skip rowspan="2" class="numeric ci-fg">JUMLAH FG</th>
                </tr>
                <tr>
                    @foreach ($projectionPeriods as $projectionPeriod)
                        @php
                            $tone = $loop->index % 3;
                        @endphp
                        @foreach ($monthColumns as $label => $field)
                            <th scope="col" data-column-filter-field="{{ ($projectionPeriod?->month->format('Y-m-d') ?? 'forecast').':'.$field }}" data-column-filter-label="{{ $label.' '.($projectionPeriod?->month->format('M-Y') ?? 'BULAN FORECAST') }}" @class(['numeric', 'ci-month-label', 'ci-tone-'.$tone, 'ci-month-start' => $loop->first])>{{ $label }}</th>
                        @endforeach
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        @foreach ($columns as $label => $field)
                            @php
                                $columnIndex = array_search($field, $columnFields, true);
                            @endphp
                            <td
                                data-ci-column="{{ $columnIndex }}"
                                data-ci-freeze="{{ $columnIndex }}"
                                @class([
                                'numeric' => in_array($field, ['snp', 'price'], true),
                                'code' => in_array($field, ['part_no_erp', 'part_no_old'], true),
                                'wrap' => in_array($field, ['part_name', 'specification'], true),
                                'ci-material' => $field === 'part_no_erp',
                                'ci-detail' => in_array($field, $detailFields, true),
                            ])>
                                @forelse ($row['metadata'][$field] as $value)
                                    <span class="d-block" data-column-value>
                                        @if ($field === 'price'){{ \App\Models\BomMaster::formatPrice($value) }}
                                        @elseif ($field === 'snp'){{ $format($value) }}
                                        @else{{ $value }}@endif
                                    </span>
                                @empty
                                    —
                                @endforelse
                                @if ($field === 'part_no_erp')
                                    <small class="d-block text-secondary" data-material-source="{{ $row['source'] }}">{{ $row['source'] }}</small>
                                @endif
                            </td>
                        @endforeach
                        @foreach ($projectionPeriods as $projectionPeriod)
                            @php
                                $calculation = $projectionPeriod ? $row['months'][$projectionPeriod->month->format('Y-m-d')] : $row;
                                $tone = $loop->index % 3;
                                $levelState = $calculation['stock_level'] === null || $calculation['target_level'] === null
                                    ? 'empty'
                                    : (bccomp($calculation['stock_level'], $calculation['target_level'], 6) >= 0 ? 'ok' : 'low');
                                if ($calculation['stock_level'] !== null && bccomp($calculation['stock_level'], $warningLevel, 6) <= 0) {
                                    $levelState = 'danger';
                                }
                                $actualLevelState = $calculation['actual_stock_level'] === null || $calculation['target_level'] === null
                                    ? 'empty'
                                    : (bccomp($calculation['actual_stock_level'], $calculation['target_level'], 6) >= 0 ? 'ok' : 'low');
                            @endphp
                            <td class="numeric ci-month-cell ci-month-start ci-plan ci-tone-{{ $tone }}">
                                @php($poChange = $poChanges[$calculation['input']?->id] ?? null)
                                <strong @if ($poChange) title="{{ $poChange['description'] }}" tabindex="0" aria-label="PO. {{ $poChange['description'] }}" @endif>{{ $format($calculation['plan']) }}</strong>
                                @if ($poChange)
                                    <span class="d-block {{ $poChange['color'] }}" style="font-size: 0.68rem; font-weight: 500"
                                        data-po-change="{{ $poChange['direction'] }}" title="{{ $poChange['description'] }}"
                                        aria-label="{{ $poChange['accessible'] }}. {{ $poChange['description'] }}">
                                        <span aria-hidden="true">{{ $poChange['symbol'] }}</span> {{ $poChange['label'] }}
                                    </span>
                                @endif
                                @if ($projectionPeriod && $calculation['error'])
                                    <small class="ci-data-note" title="{{ $calculation['error'] }}" aria-label="{{ $calculation['error'] }}">
                                        <i class="bi bi-info-circle" aria-hidden="true"></i>Perlu data
                                    </small>
                                @endif
                            </td>
                            <td class="numeric ci-month-cell ci-tone-{{ $tone }}">{{ \App\Services\ImportCalculationFormula::formatInteger($calculation['forecast']) }}</td>
                            <td class="numeric ci-month-cell ci-tone-{{ $tone }}">
                                <strong>{{ \App\Services\ImportCalculationFormula::formatInteger($calculation['stock_end']) }}</strong>
                                @if ($projectionPeriod)
                                    <small class="ci-cell-note" title="{{ $calculation['opening_from_actual'] ? 'Mengikuti On Hand A3 dari penutupan bulan sebelumnya' : ($calculation['opening_auto'] ? 'Mengikuti estimasi stok akhir bulan sebelumnya' : 'Stok awal perhitungan') }}">Awal {{ number_format(round($calculation['opening_stock']), 0, '.', ',') }}</small>
                                    @if ($calculation['closed_id'])
                                        <small class="ci-cell-note d-block"><i class="bi bi-lock" aria-hidden="true"></i>Ditutup</small>
                                    @elseif ($calculation['opening_from_actual'])
                                        <small class="ci-cell-note d-block">Awal dari tutup bulan A3</small>
                                    @endif

                                @endif
                            </td>
                            <td class="numeric ci-month-cell ci-tone-{{ $tone }}">
                                <span class="ci-level ci-level-{{ $levelState }}" data-ci-projected-level>{{ \App\Services\ImportCalculationFormula::formatTwoDecimals($calculation['stock_level']) }}</span>
                                <small class="ci-cell-note d-block" data-ci-target-level>Target {{ \App\Services\ImportCalculationFormula::formatTwoDecimals($calculation['target_level']) }}</small>
                                @can('import.manage')
                                    @if ($projectionPeriod && ! $calculation['closed_id'])
                                        <a class="ci-cell-note d-block" data-ci-edit-target
                                            href="{{ route('calculation-import.edit', ['key' => $row['material_key'], 'period' => $projectionPeriod->id, 'source' => $source ?? '']) }}"
                                            aria-label="Edit target {{ $row['part_no_erp'] }} {{ $row['unit'] }} {{ $row['source'] }} {{ $projectionPeriod->month->translatedFormat('F Y') }}">Edit target</a>
                                    @endif
                                @endcan
                            </td>
                            <td class="numeric ci-month-cell ci-tone-{{ $tone }}" data-ci-actual-as-of="{{ $calculation['actual_as_of'] }}">
                                <span class="ci-level ci-level-{{ $actualLevelState }}">{{ \App\Services\ImportCalculationFormula::formatTwoDecimals($calculation['actual_stock_level']) }}</span>
                                @if ($projectionPeriod && $calculation['actual_stock'] !== null)
                                    <a class="ci-cell-note d-block" href="{{ route('a3-report.index', ['date_from' => $projectionPeriod->month->format('Y-m-d'), 'date_to' => $calculation['actual_as_of'], 'source' => $row['source']]) }}">
                                        Stok A3 {{ $format($calculation['actual_stock']) }}
                                    </a>
                                    <small class="ci-cell-note">s.d. {{ \Carbon\Carbon::parse($calculation['actual_as_of'])->translatedFormat('d M Y') }}</small>
                                    @if ($calculation['actual_stock_level'] === null)
                                        <small class="ci-cell-note">Perlu USE bulan berikutnya</small>
                                    @endif
                                @else
                                @endif
                            </td>
                        @endforeach
                        <td class="numeric ci-fg">
                            @if ($period)
                                <a class="ci-fg-link" title="Jumlah FG bulan {{ $period->month->format('M-Y') }}" href="{{ route('bom-conversion.index', ['period' => $period->id, 'source' => $row['source'], 'q' => $row['part_no_erp']]) }}">{{ $row['fg_count'] }}</a>
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    @unless ($columnFilters)
                    <tr>
                        <td colspan="{{ count($columns) + count($monthColumns) * $projectionPeriods->count() + 1 }}" class="p-0">
                            <x-empty-state icon="globe2"
                                :title="request()->filled('q') ? 'Material tidak ditemukan' : 'Belum ada material sesuai SOURCE'"
                                :message="request()->filled('q') ? 'Coba kata pencarian lain.' : 'Tambahkan material dengan SOURCE yang dipilih pada BOM Master.'" />
                        </td>
                    </tr>
                    @endunless
                @endforelse
            </tbody>
        </x-table>
        </x-table-column-filters>
        <x-pagination :records="$rows" detailed />
    </div>
    <details class="ci-help mt-3">
        <summary><i class="bi bi-info-circle" aria-hidden="true"></i>Dasar perhitungan</summary>
        <p>Plan dihitung dan disimpan saat target berubah, memakai USE terkini, stok awal, dan pembulatan SNP. Perubahan USE saja mempertahankan Plan tersimpan. Estimasi stok end = stok akhir bulan sebelumnya + plan − forecast. Level stock proyeksi = estimasi stok end ÷ forecast bulan kalender berikutnya. Level aktual = saldo A3 (Beginning + Actual Receipt − Actual Out) sampai hari ini ÷ USE bulan berikutnya. Transaksi bertanggal mendatang belum dihitung. Sesudah tutup bulan, stok awal berikutnya memakai On Hand A3 akhir bulan yang disahkan; estimasi dan level bulan tertutup disimpan. Target hanya berlaku pada bulan yang diisi; jumlah FG mengikuti bulan awal yang dipilih.</p>
    </details>
@endsection
