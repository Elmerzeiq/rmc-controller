@extends('layouts.app')
@section('title', 'Edit BOM')
@section('content')
    <x-page-header
        :title="'Revisi BOM · ' . $bom->part_no_fg_erp"
        section="Master BOM"
        :subtitle="$bom->part_no_erp . ' / ' . $bom->source"
    >
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('bom.index') : url()->previous(route('bom.create')) }}">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            Kembali
        </a>
    </x-page-header>
    <form method="POST" action="{{ route('bom.preview') }}">
        @csrf
        <input type="hidden" name="bom_id" value="{{ $bom->id }}" />
        <x-card title="Data master BOM">
            <div class="row g-3">
                <div class="col-md-6 col-xl-3">
                    <x-form.master-input
                        name="div"
                        label="Div"
                        :options="$referenceOptions['div']"
                        :value="$bom->div"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.master-input
                        name="customer"
                        label="CUSTOMER"
                        :options="$referenceOptions['customer']"
                        :value="$bom->customer"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="model_name"
                        label="MODEL NAME"
                        :value="$bom->model_name"
                        maxlength="255"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="model_code"
                        label="MODEL CODE"
                        :value="$bom->model_code"
                        maxlength="255"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="part_no_fg"
                        label="PART NO FG"
                        :value="$bom->part_no_fg"
                        maxlength="255"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="part_no_fg_erp"
                        label="PART NO FG ERP"
                        :value="$bom->part_no_fg_erp"
                        maxlength="255"
                        required
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.select
                        name="source"
                        label="SOURCE"
                        :options="['LOCAL' => 'LOCAL', 'IMPORT' => 'IMPORT']"
                        :value="$bom->source ?? 'LOCAL'"
                        required
                        :placeholder="null"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.master-input
                        name="supplier_raw"
                        label="SUPPLIER"
                        :options="$referenceOptions['supplier_raw']"
                        :value="$bom->supplier_raw"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.master-input
                        name="status"
                        label="STATUS"
                        :options="$referenceOptions['status']"
                        :value="$bom->status"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.category-input :options="$categories" :value="$bom->category" />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="part_no_erp"
                        label="PART NO ERP"
                        :value="$bom->part_no_erp"
                        maxlength="255"
                        required
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="part_name"
                        label="PART NAME"
                        :value="$bom->part_name"
                        maxlength="255"
                        placeholder="Nama material"
                    />
                </div>
                <div class="col-md-12 col-xl-6">
                    <x-form.textarea
                        name="specification"
                        label="SPESIFIKASI"
                        :value="$bom->specification"
                        rows="2"
                        maxlength="1000"
                        placeholder="Ukuran, bahan, tipe, atau spesifikasi material"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="ukuran_material"
                        label="UKURAN MATERIAL"
                        inputmode="numeric"
                        pattern="[1-9][0-9]*|[1-9][0-9]{0,2}(\.[0-9]{3})+"
                        maxlength="13"
                        data-integer-group="10"
                        :value="$bom->ukuran_material"
                        help="Bilangan bulat positif dengan pemisah ribuan otomatis; digunakan untuk perhitungan forecast."
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="price"
                        label="HARGA"
                        :value="$bom->price"
                        inputmode="decimal"
                        pattern="([0-9]{1,3}(\.[0-9]{3})+|[0-9]+)(,[0-9]{1,6})?"
                        maxlength="24"
                        data-bom-price
                        placeholder="1.500,00"
                        help="Rupiah per UNIT. Pemisah ribuan otomatis; desimal maksimal 6 angka."
                    />
                </div>

                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="part_no_old"
                        label="PART NO OLD"
                        :value="$bom->part_no_old"
                        maxlength="255"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="snp"
                        label="SNP"
                        inputmode="decimal"
                        pattern="[0-9]+([.,][0-9]{1,6})?"
                        :value="$bom->snp"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="use"
                        label="USE"
                        inputmode="decimal"
                        pattern="([0-9]{1,3}(\.[0-9]{3})+|[0-9]+)(,[0-9]{1,4})?"
                        maxlength="21"
                        data-grouped-decimal="12"
                        :value="$bom->use"
                        help="Kosong dianggap 0; kebutuhan material untuk baris ini menjadi 0."
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.input
                        name="rasio_ng"
                        label="RASIO NG"
                        inputmode="decimal"
                        pattern="[0-9]+([.,][0-9]{1,6})?"
                        :value="$bom->rasio_ng"
                    />
                </div>
                <div class="col-md-6 col-xl-3">
                    <x-form.select
                        name="unit"
                        label="UNIT"
                        :options="$units"
                        :value="$bom->unit"
                        placeholder="Pilih unit (opsional)"
                        help="Kelola satuan melalui Master data > Unit."
                    />
                </div>
            </div>
        </x-card>
        <div class="panel-note mt-4">
            Satu baris menghubungkan satu FG dengan satu material. Tambahkan baris lain untuk material berikutnya pada FG yang
            sama. VALIDASI SO dihitung otomatis dari SO aktif pada rencana aktif yang dipilih. USE dapat memakai maksimal 4 angka desimal
            dan pemisah ribuan ditambahkan otomatis. SNP dan RASIO NG dapat memakai desimal koma atau titik tanpa pemisah ribuan.
            Master BOM ini dipakai ulang oleh SO pada seluruh periode bulanan.
        </div>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-primary" type="submit">Preview BOM</button>
            <a class="btn btn-light" href="{{ route('bom.index') }}">Batal</a>
        </div>
    </form>
@endsection
