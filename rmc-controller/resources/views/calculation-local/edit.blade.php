@extends('layouts.app')
@section('title', 'Input Calculation Local')
@section('content')
    <x-page-header section="Calculation Local" title="Input stok dan rencana PO" subtitle="Input kuantitas dalam UNIT material, tanpa pemisah ribuan.">
        <a class="btn btn-outline-secondary" href="{{ route('calculation-local.index', ['cycle' => $cycle->id, 'period' => $period->id]) }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">
        <strong>{{ $row['part_no_erp'] }} · LOCAL · {{ $row['unit'] ?? 'Unit belum ditentukan' }}</strong>
        <div>{{ $cycle->name }} · {{ $period->month->translatedFormat('F Y') }}</div>
        <div>SO/PLAN: @number($row['demand']) · FC+1: @number($row['fc1']) · FC+2: @number($row['fc2'])</div>
        <div>Stok harus merupakan stok awal bulan. Isi 0 jika tidak ada; kolom kosong tetap dianggap belum tersedia.</div>
        @if ($row['unit'] === null)
            <div class="text-warning">Lengkapi UNIT pada master BOM agar satuan material jelas.</div>
        @endif
    </div>
    <form method="POST" action="{{ route('calculation-local.store') }}" class="card">
        @csrf
        <input type="hidden" name="kind" value="material" />
        <input type="hidden" name="cycle" value="{{ $cycle->id }}" />
        <input type="hidden" name="period" value="{{ $period->id }}" />
        <input type="hidden" name="revision" value="{{ $plan?->revision ?? 0 }}" />
        <input type="hidden" name="cycle_revision" value="{{ $cycle->revision }}" />
        <input type="hidden" name="material_key" value="{{ $row['material_key'] }}" />
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="supplier" class="form-label">Supplier pembelian</label>
                    <select class="form-select" name="supplier" id="supplier" @required(count($row['metadata']['supplier_raw']) > 0)>
                        <option value="">Pilih supplier</option>
                        @foreach ($row['metadata']['supplier_raw'] as $supplier)
                            <option value="{{ $supplier }}" @selected(old('supplier', $row['supplier']) === $supplier)>{{ $supplier }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Pilih satu supplier untuk rencana total ini. Kebutuhan seluruh FG dihitung sekali.</div>
                </div>
                <div class="col-md-6">
                    <label for="part_name" class="form-label">Part name (opsional)</label>
                    <input class="form-control" name="part_name" id="part_name" maxlength="255" value="{{ old('part_name', $row['input']?->part_name) }}" />
                </div>
                <div class="col-md-4">
                    <label for="po_before" class="form-label">PO BEFORE{{ $row['po_before_auto'] ? ' (otomatis)' : ' awal (manual)' }}</label>
                    @if ($row['po_before_auto'])
                        <input class="form-control" id="po_before" value="{{ $row['po_before'] }}" readonly aria-describedby="po_before_help" />
                        <div class="form-text" id="po_before_help">Dari TOTAL PO {{ $row['po_before_month'] }} (PO utama + ADD). Perbarui PO bulan tersebut untuk mengubah nilainya.</div>
                    @else
                        <input class="form-control" name="po_before" id="po_before" inputmode="decimal" maxlength="21" value="{{ old('po_before', $row['po_before']) }}" aria-describedby="po_before_help" />
                        <div class="form-text" id="po_before_help">Total PO {{ $row['po_before_month'] }} belum tersedia atau belum lengkap untuk material dan UNIT ini. Isi nilai awal jika diketahui; kosongkan jika belum tersedia.</div>
                        @error('po_before')<div class="text-danger small">{{ $message }}</div>@enderror
                    @endif
                </div>
                @foreach (['stock_wh1' => 'Stok awal WH1', 'stock_wh2' => 'Stok awal WH2', 'po_quantity' => 'PO utama bulan ini', 'additional_po' => 'ADD / tambahan PO'] as $field => $label)
                    <div class="col-md-4">
                        <label for="{{ $field }}" class="form-label">{{ $label }}</label>
                        <input class="form-control" name="{{ $field }}" id="{{ $field }}" inputmode="decimal" maxlength="21" value="{{ old($field, $row['input']?->$field) }}" />
                        @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
                    </div>
                @endforeach
            </div>
            <div class="form-text mt-3">Gunakan koma atau titik untuk desimal, tanpa pemisah ribuan. Isi WH1 dan WH2 untuk menghitung stok; isi PO utama dan ADD untuk menghitung total PO.</div>
        </div>
        <div class="card-footer d-flex gap-2">
            <button type="submit" class="btn btn-primary">Simpan &amp; hitung</button>
            <a class="btn btn-light" href="{{ route('calculation-local.index', ['cycle' => $cycle->id, 'period' => $period->id]) }}">Batal</a>
        </div>
    </form>
@endsection
