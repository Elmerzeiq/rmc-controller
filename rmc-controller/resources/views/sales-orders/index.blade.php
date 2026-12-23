@extends('layouts.app')
@section('title', 'Data SO')
@section('content')
    <x-page-header
        title="Data SO"
        section="Sales order"
        subtitle="Data sales order yang sudah dikonfirmasi, dengan qty per bulan forecast."
    >
        @can('import.manage')
            <a class="btn btn-primary" href="{{ route('sales-orders.create', []) }}">
                <i class="bi bi-plus-lg"></i>
                Tambah SO
            </a>
            <a class="btn btn-light" href="{{ route('imports.so.index', []) }}">
                <i class="bi bi-file-earmark-excel"></i>
                Import Excel
            </a>
        @endcan
        @if ($planning)
            <a class="btn btn-light" href="{{ route('bom-conversion.index', []) }}">
                <i class="bi bi-diagram-3"></i>
                BOM Conversion
            </a>
            <a
                class="btn btn-primary"
                href="{{ route('sales-orders.index', [...request()->except('page'), 'export' => 1]) }}"
            >
                <i class="bi bi-download"></i>
                Export Excel
            </a>
        @endif
    </x-page-header>
    <div class="card mb-4">
        <form class="filter-bar border-0" method="GET" action="{{ route('sales-orders.index') }}">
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
            <div class="filter-grow">
                <label class="form-label" for="q">Cari data SO</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="Customer, destination, model, part no, atau ERP FG"
                />
            </div>
            <x-pagination :records="$rows" controls />
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('sales-orders.index', []) }}">
                Reset filter
            </a>
        </form>
    </div>
    @if (!$planning)
        <div class="card">
            <x-empty-state
                icon="table"
                title="Belum ada rencana aktif"
                message="Tambah SO manual atau import Excel untuk mulai menampilkan data."
            />
        </div>
    @else
        <div class="card">
            <div class="card-header d-flex justify-content-between gap-3 flex-wrap">
                <span>SO aktif · {{ $planning->name }}</span>
                <span class="small text-secondary">Qty per bulan forecast</span>
            </div>
            @if ($rows->count() || $columnFilters)
                <div class="so-table-tools" role="toolbar" aria-label="Pengaturan ukuran tabel SO">
                    <button class="btn btn-light btn-sm" type="button" data-so-table-autofit>
                        <i class="bi bi-arrows-angle-expand" aria-hidden="true"></i>
                        Auto-fit
                    </button>
                    <button class="btn btn-light btn-sm" type="button" data-so-table-wrap aria-pressed="false">
                        <i class="bi bi-text-wrap" aria-hidden="true"></i>
                        Wrap text
                    </button>
                    <span class="small text-secondary">Tarik tepi header untuk lebar kolom dan tepi nomor baris untuk tinggi baris.</span>
                </div>
                @php
                    $deleteScope = $selectedPeriods->isEmpty() ? '' : ($selectedPeriods->count() === 1
                        ? $selectedPeriods->first()->month->translatedFormat('F Y')
                        : $selectedPeriods->first()->month->format('M Y') . ' — ' . $selectedPeriods->last()->month->format('M Y'));
                @endphp
                <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $rows->total()]">
                    <x-table data-sales-orders-table data-table-key="master-so">
                        <thead>
                            <tr>
                                <th scope="col" data-column-filter-skip>No</th>
                                @foreach ($soFields as $label => $field)
                                    <th data-column-filter-field="{{ $field }}">{{ $label }}</th>
                                @endforeach
                                <th scope="col" data-column-filter-field="validasi_bom">VALIDASI BOM</th>
                                @foreach ($selectedPeriods as $period)
                                    <th class="numeric" data-column-filter-field="month_{{ $period->id }}">{{ $period->month->format('M-y') }}</th>
                                @endforeach
                                @if (auth()->user()->can('import.manage') || auth()->user()->can('admin'))
                                    <th data-column-filter-skip>Aksi</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php $order = $row['order']; @endphp
                                <tr>
                                    <td class="table-row-number" data-row-number>{{ $rows->firstItem() + $loop->index }}</td>
                                    @foreach ($soFields as $field)
                                        <td
                                            @class([
                                                'code' => in_array($field, ['customer_code', 'model_code', 'part_no', 'erp_no'], true),
                                                'wrap' => in_array($field, ['customer_name', 'model_name'], true)
                                            ])
                                        >
                                            {{ $order->$field ?? '—' }}
                                        </td>
                                    @endforeach
                                    <td>
                                        <span @class(['badge', 'text-bg-success' => $row['validasi_bom'] === 'OK', 'text-bg-warning' => $row['validasi_bom'] === 'CEK'])>
                                            {{ $row['validasi_bom'] }}
                                        </span>
                                    </td>
                                    @foreach ($selectedPeriods as $period)
                                        <td class="numeric fw-semibold">@integer($row['months'][$period->id])</td>
                                    @endforeach
                                    @if (auth()->user()->can('import.manage') || auth()->user()->can('admin'))
                                        <td>
                                            <div class="d-flex gap-2 flex-wrap">
                                                @can('import.manage')
                                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('sales-orders.edit', $order) }}">
                                                        <i class="bi bi-pencil"></i>
                                                        Edit
                                                    </a>
                                                @endcan
                                                @can('admin')
                                                    <form
                                                        method="POST"
                                                        action="{{ route('sales-orders.destroy', $order) }}"
                                                        data-confirm="Hapus SO customer {{ $order->customer_code }}, ERP {{ $order->erp_no }}, part {{ $order->part_no ?? '—' }}, destination {{ $order->destination ?? '—' }} pada {{ $deleteScope }} di rencana aktif {{ $planning->name }}? Qty pada periode tersebut akan dihapus."
                                                    >
                                                        @csrf
                                                        @method('DELETE')
                                                        <input type="hidden" name="revision" value="{{ $planning->revision }}" />
                                                        <input type="hidden" name="confirmed" value="1" />
                                                        <input type="hidden" name="q" value="{{ request('q') }}" />
                                                        @if (request()->filled('period'))
                                                            <input type="hidden" name="period" value="{{ $selectedPeriods->first()->id }}" />
                                                        @endif
                                                        <button
                                                            class="btn btn-outline-danger btn-sm"
                                                            type="submit"
                                                            aria-label="Hapus SO {{ $order->customer_code }} untuk {{ $order->erp_no }}"
                                                        >
                                                            <i class="bi bi-trash"></i>
                                                            Hapus
                                                        </button>
                                                    </form>
                                                @endcan
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </x-table>
                </x-table-column-filters>
                <x-pagination :records="$rows" detailed />
            @else
                <x-empty-state
                    icon="table"
                    title="Belum ada data SO untuk pilihan ini"
                    message="Pastikan SO sudah dikonfirmasi dan pilihan rencana aktif, bulan, serta pencarian sesuai data."
                />
            @endif
        </div>
        <div class="panel-note mt-3">
            Data mengikuti revisi SO terbaru. Customer, destination, model, dan part yang berbeda ditampilkan terpisah.
            Qty nol tetap ditampilkan sebagai 0, sedangkan tanda — berarti belum ada data untuk bulan tersebut.
            VALIDASI BOM: OK jika PART NO ERP SO cocok persis dengan PART NO FG ERP pada BOM aktif terbaru; CEK jika tidak cocok.
            Filter kolom berlaku pada seluruh data, termasuk halaman lainnya.
            Export Excel mengikuti filter dan mencakup seluruh hasil.
            @can('admin')
                Hapus mengikuti bulan yang ditampilkan: pilih satu bulan untuk menghapus qty bulan tersebut,
                atau semua bulan untuk menghapus baris SO pada seluruh periode dalam rencana aktif ini.
            @endcan
        </div>
    @endif
@endsection
