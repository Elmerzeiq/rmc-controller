@extends('layouts.app')
@section('title', 'Data SO')
@section('content')
    <x-page-header
        title="Data SO"
        section="Sales order"
        subtitle="Data sales order yang sudah dikonfirmasi, dengan qty per bulan forecast."
    >
        @can('import.manage')
            <a class="btn btn-primary" href="{{ route('sales-orders.create', $cycle ? ['cycle' => $cycle->id] : []) }}">
                <i class="bi bi-plus-lg"></i>
                Tambah SO
            </a>
            <a class="btn btn-light" href="{{ route('imports.so.index', $cycle ? ['cycle' => $cycle->id] : []) }}">
                <i class="bi bi-file-earmark-excel"></i>
                Import Excel
            </a>
        @endcan
        @if ($cycle)
            <a class="btn btn-light" href="{{ route('bom-conversion.index', ['cycle' => $cycle->id]) }}">
                <i class="bi bi-diagram-3"></i>
                BOM Conversion
            </a>
            <a
                class="btn btn-primary"
                href="{{ route('sales-orders.index', [...request()->except('page'), 'cycle' => $cycle->id, 'export' => 1]) }}"
            >
                <i class="bi bi-download"></i>
                Export Excel
            </a>
        @endif
    </x-page-header>
    <div class="card mb-4">
        <form class="filter-bar border-0" method="GET" action="{{ route('sales-orders.index') }}">
            <x-cycle-filter :cycles="$cycles" :cycle="$cycle" data-cycle-reload />
            <div>
                <label class="form-label" for="period">Bulan forecast</label>
                <select class="form-select" name="period" id="period">
                    <option value="">Semua bulan dalam siklus</option>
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
            <button class="btn btn-primary" type="submit">Tampilkan</button>
            <a class="btn btn-light" href="{{ route('sales-orders.index', $cycle ? ['cycle' => $cycle->id] : []) }}">
                Reset filter
            </a>
        </form>
    </div>
    @if (!$cycle)
        <div class="card">
            <x-empty-state
                icon="table"
                title="Belum ada planning cycle"
                message="Buat planning cycle, lalu tambah SO manual atau import Excel untuk mulai menampilkan data."
            />
        </div>
    @else
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Baris SO" :value="$rows->total()" icon="table" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Customer" :value="$summary['customers']" icon="people" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="ERP FG" :value="$summary['fgs']" icon="box" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <x-summary-card label="Bulan forecast" :value="$selectedPeriods->count()" icon="calendar3" />
            </div>
        </div>
        <div class="card">
            <div class="card-header d-flex justify-content-between gap-3 flex-wrap">
                <span>SO aktif · {{ $cycle->name }}</span>
                <span class="small text-secondary">Qty per bulan forecast</span>
            </div>
            @if ($rows->count())
                @php
                    $deleteScope = $selectedPeriods->count() === 1
                        ? $selectedPeriods->first()->month->translatedFormat('F Y')
                        : $selectedPeriods->first()->month->format('M Y') . ' — ' . $selectedPeriods->last()->month->format('M Y');
                @endphp
                <x-table data-sales-orders-table>
                    <thead>
                        <tr>
                            @foreach ($soFields as $label => $field)
                                <th @class(['sticky-cell' => $loop->first])>{{ $label }}</th>
                            @endforeach
                            @foreach ($selectedPeriods as $period)
                                <th class="numeric">{{ $period->month->format('M-y') }}</th>
                            @endforeach
                            @if (auth()->user()->can('import.manage') || auth()->user()->can('admin'))
                                <th>Aksi</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php $order = $row['order']; @endphp
                            <tr>
                                @foreach ($soFields as $field)
                                    <td
                                        @class([
                                            'sticky-cell' => $loop->first,
                                            'code' => in_array($field, ['customer_code', 'model_code', 'part_no', 'erp_no'], true),
                                            'wrap' => in_array($field, ['customer_name', 'model_name'], true)
                                        ])
                                    >
                                        {{ $order->$field ?? '—' }}
                                    </td>
                                @endforeach
                                @foreach ($selectedPeriods as $period)
                                    <td class="numeric fw-semibold">@number($row['months'][$period->id])</td>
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
                                                    data-confirm="Hapus SO customer {{ $order->customer_code }}, ERP {{ $order->erp_no }}, part {{ $order->part_no ?? '—' }}, destination {{ $order->destination ?? '—' }} pada {{ $deleteScope }} di siklus {{ $cycle->name }}? Qty pada periode tersebut akan dihapus."
                                                >
                                                    @csrf
                                                    @method('DELETE')
                                                    <input type="hidden" name="revision" value="{{ $cycle->revision }}" />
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
                <x-pagination :records="$rows" />
            @else
                <x-empty-state
                    icon="table"
                    title="Belum ada data SO untuk pilihan ini"
                    message="Pastikan SO sudah dikonfirmasi dan pilihan siklus, bulan, serta pencarian sesuai data."
                />
            @endif
        </div>
        <div class="panel-note mt-3">
            Data mengikuti revisi SO terbaru. Customer, destination, model, dan part yang berbeda ditampilkan terpisah.
            Qty nol tetap ditampilkan sebagai 0, sedangkan tanda — berarti belum ada data untuk bulan tersebut.
            Export Excel mengikuti filter dan mencakup seluruh hasil.
            @can('admin')
                Hapus mengikuti bulan yang ditampilkan: pilih satu bulan untuk menghapus qty bulan tersebut,
                atau semua bulan untuk menghapus baris SO pada seluruh periode dalam siklus ini.
            @endcan
        </div>
    @endif
@endsection
