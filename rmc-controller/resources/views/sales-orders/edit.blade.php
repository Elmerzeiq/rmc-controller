@extends('layouts.app')
@section('title', 'Edit SO')
@section('content')
    <x-page-header title="Edit SO" section="Data SO" subtitle="Satu rencana aktif dengan qty per bulan forecast.">
        @can('import.view')
            <a class="btn btn-light" href="{{ route('sales-orders.index') }}">Data SO</a>
        @endcan
    </x-page-header>
    <x-so-input-method active="manual" />
    <form class="card mb-4" method="GET" action="{{ route('sales-orders.edit', $order) }}">
        <div class="filter-bar border-0">
            <div><x-form.month-picker name="base_month" label="Periode awal" :value="$baseMonth" /></div>
            <div><x-form.month-picker name="end_month" label="Periode akhir" :value="$endMonth" /></div>
            <div>
                <x-form.select name="mode" label="Mode" :options="['upsert' => 'Tambah/perbarui SO', 'continue' => 'Tambah bulan', 'revise' => 'Revisi SO pada bulan terpilih']" :value="$mode" :placeholder="null" required />
            </div>
            <button class="btn btn-light" type="submit">Tampilkan bulan</button>
        </div>
    </form>
    <form method="POST" action="{{ route('sales-orders.preview') }}">
        @csrf
        <input type="hidden" name="revision" value="{{ $planning->revision }}" />
        <input type="hidden" name="mode" value="{{ $mode }}" />
        <input type="hidden" name="base_month" value="{{ $baseMonth }}" />
        <input type="hidden" name="end_month" value="{{ $endMonth }}" />
        <input type="hidden" name="sales_order_id" value="{{ $order->id }}" />
        <x-card title="Identitas sales order" class="mb-4">
            <p class="small text-secondary">Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.</p>
            <div class="row g-3">
                @foreach (\App\Services\ExcelHeaderMapper::SO as $label => $field)
                    <div class="col-md-6 col-xl-3">
                        <x-form.input :name="$field" :label="$label" :value="$order->$field" maxlength="255" :required="in_array($field, ['customer_code', 'customer_name', 'erp_no'], true)" />
                    </div>
                @endforeach
            </div>
        </x-card>
        <x-card title="Qty per bulan forecast" class="mb-4">
            <p class="small text-secondary">
                Pada Tambah/perbarui SO, kosongkan qty yang ingin dipertahankan. Isi 0 untuk qty nol.
                Tambah bulan dan Revisi SO memerlukan qty seluruh bulan terpilih. Versi sebelumnya tetap tersimpan.
            </p>
            <div class="row g-3">
                @foreach ($periods as $period)
                    @php $month = $period->month->format('Y-m-d'); @endphp
                    <div class="col-md-6 col-xl-3">
                        <x-form.input :name="'quantities[' . $month . ']'" :label="$period->month->translatedFormat('F Y')" :value="$quantities[$month] ?? null" inputmode="decimal" placeholder="Belum ada data" />
                    </div>
                @endforeach
            </div>
        </x-card>
        <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i>Periksa & preview</button>
        @can('import.view')<a class="btn btn-light" href="{{ route('sales-orders.index') }}">Batal</a>@endcan
    </form>
@endsection
