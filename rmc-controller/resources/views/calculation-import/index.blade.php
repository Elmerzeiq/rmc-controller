@extends('layouts.app')
@section('title', 'Calculation Import')
@section('content')
    <x-page-header section="Perencanaan" title="Calculation Import" subtitle="Rencana PO material IMPORT dengan target level stok per kategori.">
        <a class="btn btn-light" href="{{ route('stock-transactions.index', request()->only('q')) }}">Transaksi stok harian</a>
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('calculation-import.targets', array_filter(['period' => $period?->id])) }}">Target level stok</a>
        @endcan
        <a class="btn btn-outline-primary" href="{{ route('calculation-import.index', [...$query, 'export' => 1]) }}">
            <i class="bi bi-download me-2"></i>Export Excel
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
                <input class="form-control" id="q" name="q" value="{{ request('q') }}" maxlength="255" placeholder="Part no, nama, spek, status, supplier, kategori, atau unit" />
            </div>
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index', array_filter(['period' => $period?->id])) }}">Reset</a>
        </form>
    </div>
    @if ($period)
        <div class="panel-note mb-3">
            <strong>{{ $period->month->translatedFormat('F Y') }} · SOURCE IMPORT</strong>
            <div>RM = maksimum 0 atau (target level × forecast {{ $next }} + forecast {{ $month }} − end stock {{ $previous }}).</div>
            <div>Stok awal memakai saldo aktual dari transaksi jika tersedia. Bulan mendatang memakai proyeksi end stock bulan sebelumnya. Level stok adalah end stock {{ $month }} ÷ forecast {{ $next }}.</div>
        </div>
    @else
        <x-alert type="info">Input atau import SO untuk menambahkan bulan forecast. Data material IMPORT tetap tersedia di bawah.</x-alert>
    @endif
    <div class="card">
        <div class="card-header">{{ $rows->total() }} material IMPORT · satu per PART NO ERP dan UNIT</div>
        <x-table data-calculation-import-table>
            <thead>
                <tr>
                    @foreach ($columns as $label => $field)
                        <th @class(['numeric' => in_array($field, ['snp', 'price'], true)])>{{ $label }}</th>
                    @endforeach
                    <th class="numeric">END STOCK {{ $previous }}</th>
                    <th class="numeric">RM {{ $month }}</th>
                    <th class="numeric">FORECAST {{ $month }}</th>
                    <th class="numeric">END STOCK {{ $month }}</th>
                    <th class="numeric">LEVEL STOCK</th>
                    <th class="numeric">FORECAST {{ $next }}</th>
                    <a class="btn btn-light" href="{{ route('stock-transactions.index', request()->only('q')) }}">Transaksi stok harian</a>
        @can('import.manage')<th>Input</th>@endcan
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        @foreach ($columns as $field)
                            <td @class(['numeric' => in_array($field, ['snp', 'price'], true), 'code' => in_array($field, ['part_no_erp', 'part_no_old'], true), 'wrap' => in_array($field, ['part_name', 'specification'], true)])>
                                @forelse ($row['metadata'][$field] as $value)
                                    <span class="d-block" @if (in_array($field, ['part_name', 'specification'], true)) style="max-width: 320px; white-space: pre-line; overflow-wrap: anywhere" @endif>
                                        @if ($field === 'snp')@integer($value)
                                        @elseif ($field === 'price'){{ \App\Models\BomMaster::formatPrice($value) }}
                                        @else{{ $value }}@endif
                                    </span>
                                @empty
                                    —
                                @endforelse
                            </td>
                        @endforeach
                        <td class="numeric">
                            @number($row['opening_stock'])
                            @if ($row['opening_auto'])<small class="d-block text-secondary">{{ $row['opening_source'] === 'actual' ? 'Saldo aktual' : 'Proyeksi ' . $previous }}</small>@endif
                        </td>
                        <td class="numeric">
                            @number($row['rm'])
                            @if ($period && $row['rm'] === null)
                                <small class="d-block text-secondary text-wrap" style="max-width: 240px">
                                    {{ $row['target_error'] ?? ($row['opening_stock'] === null ? 'Isi stok awal.' : ($row['forecast'] === null ? 'Forecast bulan ini belum tersedia.' : 'Forecast bulan berikutnya belum tersedia.')) }}
                                </small>
                            @endif
                        </td>
                        <td class="numeric">@number($row['forecast'])</td>
                        <td class="numeric">@number($row['end_stock'])</td>
                        <td class="numeric">
                            {{ $row['stock_level'] === null ? '—' : str_replace('.', ',', rtrim(rtrim($row['stock_level'], '0'), '.')) }}
                            @if ($row['target_level'] !== null)<small class="d-block text-secondary">Target {{ str_replace('.', ',', rtrim(rtrim($row['target_level'], '0'), '.')) }}</small>@endif
                            @if ($row['next_forecast'] !== null && bccomp($row['next_forecast'], '0', 6) === 0)<small class="d-block text-secondary">Forecast berikutnya 0</small>@endif
                        </td>
                        <td class="numeric">@number($row['next_forecast'])</td>
                        <a class="btn btn-light" href="{{ route('stock-transactions.index', request()->only('q')) }}">Transaksi stok harian</a>
        @can('import.manage')
                            <td>
                                @if ($period && !$row['opening_auto'])
                                    <a class="btn btn-sm btn-light" href="{{ route('calculation-import.edit', ['key' => $row['material_key'], 'period' => $period->id]) }}">Input stok awal</a>
                                @elseif ($row['opening_auto'])
                                    <span class="small text-secondary">Stok otomatis</span>
                                @else
                                    —
                                @endif
                            </td>
                        @endcan
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($columns) + 6 + (auth()->user()->can('import.manage') ? 1 : 0) }}" class="p-0">
                            <x-empty-state icon="globe2" :title="request()->filled('q') ? 'Material tidak ditemukan' : 'Belum ada material IMPORT'" :message="request()->filled('q') ? 'Coba kata pencarian lain.' : 'Tambahkan material dengan SOURCE IMPORT pada BOM Master untuk menampilkannya di sini.'" />
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </x-table>
        @if ($rows->hasPages())<div class="card-footer">{{ $rows->links() }}</div>@endif
    </div>
@endsection
