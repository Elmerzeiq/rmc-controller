@extends('layouts.app')
@section('title', 'Calculation Import')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Perencanaan" title="Calculation Import" subtitle="Plan material IMPORT dari forecast akumulasi material, target level stok, dan SNP.">
        <a class="btn btn-outline-primary" href="{{ route('calculation-import.index', [...$query, 'export' => 1]) }}">
            <i class="bi bi-download me-2" aria-hidden="true"></i>Export Excel
        </a>
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" class="filter-bar border-0" action="{{ route('calculation-import.index') }}">
            <div>
                <label class="form-label" for="period">Bulan forecast</label>
                <select class="form-select" name="period" id="period" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                    @empty
                        <option value="">Belum ada bulan forecast</option>
                    @endforelse
                </select>
            </div>
            <div class="filter-grow">
                <label class="form-label" for="q">Cari material</label>
                <input class="form-control" type="search" id="q" name="q" value="{{ request('q') }}" maxlength="255"
                    placeholder="Part no ERP/customer, nama, spesifikasi, supplier, kategori, status, atau unit" />
            </div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index', request()->only('period')) }}">Reset</a>
        </form>
    </div>
    @if ($period)
        <div class="panel-note mb-3">
            <strong>{{ $period->month->translatedFormat('F Y') }} · SOURCE IMPORT</strong>
            <div>Plan dibulatkan ke atas ke kelipatan SNP untuk mencapai target level stok. Stock end = stock end {{ $previous }} + plan {{ $month }} − forecast {{ $month }}.</div>
            <div>Stock level aktual = stock end {{ $month }} ÷ forecast {{ $next }}. Target diinput manual; stock end bulan sebelumnya diteruskan otomatis setelah bulan awal diisi.</div>
        </div>
    @else
        <x-alert type="info">Input atau import SO untuk menambahkan bulan forecast. Material IMPORT tetap tampil di bawah.</x-alert>
    @endif
    <div class="card">
        <div class="card-header">{{ $rows->total() }} material IMPORT · satu per PART NO ERP dan UNIT</div>
        <x-table data-calculation-import-table>
            <thead>
                <tr>
                    @foreach ($columns as $label => $field)
                        <th @class(['numeric' => in_array($field, ['snp', 'price'], true)])>{{ $label }}</th>
                    @endforeach
                    <th class="numeric">PLAN {{ $month }}</th>
                    <th class="numeric">FORECAST {{ $month }}</th>
                    <th class="numeric">STOCK END {{ $month }}</th>
                    <th class="numeric">STOCK LEVEL</th>
                    <th class="numeric">JUMLAH FG</th>
                    @can('import.manage')<th>Input</th>@endcan
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        @foreach ($columns as $field)
                            <td @class(['numeric' => in_array($field, ['snp', 'price'], true),
                                'code' => in_array($field, ['part_no_erp', 'part_no_old'], true),
                                'wrap' => in_array($field, ['part_name', 'specification'], true)])>
                                @forelse ($row['metadata'][$field] as $value)
                                    <span class="d-block" @if (in_array($field, ['part_name', 'specification'], true)) style="white-space: pre-line; overflow-wrap: anywhere; max-width: 320px" @endif>
                                        @if ($field === 'price'){{ \App\Models\BomMaster::formatPrice($value) }}
                                        @elseif ($field === 'snp'){{ $format($value) }}
                                        @else{{ $value }}@endif
                                    </span>
                                @empty
                                    —
                                @endforelse
                            </td>
                        @endforeach
                        <td class="numeric">
                            <strong>{{ $format($row['plan']) }}</strong>
                            @if ($period && $row['error'])
                                <small class="d-block text-secondary text-wrap" style="max-width: 240px">{{ $row['error'] }}</small>
                            @endif
                        </td>
                        <td class="numeric">{{ $format($row['forecast']) }}</td>
                        <td class="numeric">
                            {{ $format($row['stock_end']) }}
                            @if ($period)
                                <small class="d-block text-secondary">Awal {{ $format($row['opening_stock']) }}{{ $row['opening_auto'] ? ' · Otomatis' : '' }}</small>
                            @endif
                        </td>
                        <td class="numeric">
                            {{ $format($row['stock_level']) }}
                            <small class="d-block text-secondary">Target {{ $format($row['target_level']) }}</small>
                            @if ($period)<small class="d-block text-secondary">FC {{ $next }}: {{ $format($row['next_forecast']) }}</small>@endif
                            @if ($row['next_forecast'] !== null && bccomp($row['next_forecast'], '0', 6) === 0)
                                <small class="d-block text-secondary">Forecast berikutnya nol; level tidak dihitung.</small>
                            @endif
                        </td>
                        <td class="numeric">
                            @if ($period)
                                <a href="{{ route('bom-conversion.index', ['period' => $period->id, 'source' => 'IMPORT', 'q' => $row['part_no_erp']]) }}">{{ $row['fg_count'] }}</a>
                            @else
                                —
                            @endif
                        </td>
                        @can('import.manage')
                            <td>
                                @if ($period)
                                    <a class="btn btn-sm btn-light text-nowrap" href="{{ route('calculation-import.edit', ['key' => $row['material_key'], 'period' => $period->id]) }}">Input stok &amp; target</a>
                                @else
                                    —
                                @endif
                            </td>
                        @endcan
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($columns) + 5 + (auth()->user()->can('import.manage') ? 1 : 0) }}" class="p-0">
                            <x-empty-state icon="globe2"
                                :title="request()->filled('q') ? 'Material tidak ditemukan' : 'Belum ada material IMPORT'"
                                :message="request()->filled('q') ? 'Coba kata pencarian lain.' : 'Tambahkan material SOURCE IMPORT pada BOM Master.'" />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-table>
        <x-pagination :records="$rows" />
    </div>
@endsection
