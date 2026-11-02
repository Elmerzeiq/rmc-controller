@extends('layouts.app')
@section('title', 'Input SO')
@section('content')
    <x-page-header
        title="Input sales order"
        section="Data SO"
        subtitle="Isi identitas SO dan qty pada bulan forecast dalam planning cycle."
    >
        <a class="btn btn-light" href="{{ route('sales-orders.index', $cycle ? ['cycle' => $cycle->id] : []) }}">Data SO</a>
        <a class="btn btn-light" href="{{ route('imports.so.index') }}">
            <i class="bi bi-file-earmark-excel"></i>
            Import Excel
        </a>
    </x-page-header>
    <form class="card mb-4" method="GET" action="{{ route('sales-orders.create') }}">
        <div class="filter-bar border-0">
            <x-cycle-filter :cycles="$cycles" :cycle="$cycle" data-cycle-reload />
            <button class="btn btn-light" type="submit">Pilih siklus</button>
            @can('planning.manage')
                <a class="btn btn-light" href="{{ route('cycles.create') }}">Buat planning cycle</a>
            @endcan
        </div>
    </form>

    @if ($cycle && $periods->isNotEmpty())
        <form method="POST" action="{{ route('sales-orders.preview') }}">
            @csrf
            <input type="hidden" name="planning_cycle_id" value="{{ $cycle->id }}" />
            <input type="hidden" name="revision" value="{{ $cycle->revision }}" />
            <x-card title="Identitas sales order" class="mb-4">
                <div class="panel-note mb-3">
                    {{ $cycle->name }} · {{ $cycle->base_month->translatedFormat('F Y') }}
                    sampai {{ $cycle->end_month->translatedFormat('F Y') }}.
                    Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.
                </div>
                <div class="row g-3">
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="customer_code"
                            label="Customer Code"
                            :value="$order->customer_code"
                            maxlength="255"
                            required
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="customer_name"
                            label="Customer Name"
                            :value="$order->customer_name"
                            maxlength="255"
                            required
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="destination"
                            label="Destination"
                            :value="$order->destination"
                            maxlength="255"
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="model_name"
                            label="Model Name"
                            :value="$order->model_name"
                            maxlength="255"
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="model_code"
                            label="Model Code"
                            :value="$order->model_code"
                            maxlength="255"
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="part_no"
                            label="PART NO."
                            :value="$order->part_no"
                            maxlength="255"
                        />
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <x-form.input
                            name="erp_no"
                            label="Erp No"
                            :value="$order->erp_no"
                            maxlength="255"
                            required
                        />
                    </div>
                </div>
            </x-card>
            <x-card title="Qty per bulan forecast" class="mb-4">
                <p class="small text-secondary">
                    Isi sedikitnya satu bulan. Isi 0 jika qty nol; kosong berarti bulan belum memiliki data.
                    Bulan setelah akhir planning cycle tidak ditampilkan.
                </p>
                <div class="row g-3">
                    @foreach ($periods as $period)
                        <div class="col-md-6 col-xl-3">
                            <x-form.input
                                :name="'quantities[' . $period->id . ']'"
                                :label="$period->month->translatedFormat('F Y')"
                                :value="$quantities[$period->id] ?? null"
                                inputmode="decimal"
                                placeholder="Belum ada data"
                            />
                        </div>
                    @endforeach
                </div>
            </x-card>
            <button class="btn btn-primary" type="submit">
                <i class="bi bi-search"></i>
                Periksa & preview
            </button>
            <a class="btn btn-light" href="{{ route('sales-orders.index', ['cycle' => $cycle->id]) }}">Batal</a>
        </form>
    @else
        <div class="card">
            <x-empty-state
                icon="calendar3"
                title="Pilih planning cycle aktif"
                message="Buat atau pilih planning cycle yang memiliki periode bulanan sebelum mengisi SO."
            />
        </div>
    @endif
@endsection
