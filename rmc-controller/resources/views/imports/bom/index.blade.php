@extends('layouts.app')
@section('title', 'Import master BOM')
@section('content')
    <x-page-header
        title="Import master BOM"
        section="Master data"
        subtitle="Komposisi material per FG yang dipakai ulang oleh SO di seluruh periode bulanan."
    >
        <a class="btn btn-light" href="{{ auth()->user()->can('master.view') ? route('bom.index') : (auth()->user()->can('import.view') ? route('imports.bom.history') : url()->previous(route('sales-orders.create'))) }}">Kembali</a>
        <a class="btn btn-light" href="{{ route($routeKey . '.history') }}">Riwayat import</a>
    </x-page-header>
    <div class="row g-4">
        <div class="col-xl-8">
            <x-card title="Upload master BOM">
                <p>Import menambah atau memperbarui relasi
                <strong>ERP FG, PART NO FG, material, SOURCE, supplier, USE, MODEL CODE, dan MODEL NAME</strong>
                . Relasi yang tidak ada di file tetap tersimpan; gunakan nonaktifkan pada master BOM untuk menghentikan pemakaiannya.</p>
                <form method="POST" enctype="multipart/form-data" action="{{ route($routeKey . '.preview') }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label" for="file">Workbook BOM</label>
                        <input class="form-control" type="file" name="file" id="file" accept=".xlsx,.xls" required />
                        <div class="form-text">.xlsx / .xls, maksimal {{ config('rmc.upload_max_kb') / 1024 }} MB.</div>
                    </div>
                    <button class="btn btn-primary" type="submit">Periksa & preview</button>
                    <a class="btn btn-light" href="{{ route($routeKey . '.template') }}">Unduh template master BOM</a>
                </form>
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="Panduan BOM">
                <ul class="small ps-3 mb-0">
                    <li>Gunakan worksheet pertama, header pada baris 1.</li>
                    <li>Gunakan 19 kolom input sesuai template, dari Div sampai UNIT. Kode UNIT harus terdaftar dan aktif di Master Unit. File lama tanpa kolom UNIT tetap diterima.</li>
                    <li>VALIDASI SO dihitung otomatis per FG dan rencana aktif. Nilai kolom VALIDASI SO pada file lama diabaikan.</li>
                    <li>PART NO FG, USE, MODEL CODE, atau MODEL NAME yang berbeda disimpan dan dihitung sebagai baris terpisah. USE wajib diisi; isi 0 jika tidak ada kebutuhan material.</li>
                    <li>HARGA opsional: sel boleh kosong atau kolom HARGA boleh tidak disertakan. UKURAN MATERIAL juga opsional. Kolom input BOM lainnya tetap wajib diisi; VALIDASI SO dihitung otomatis.</li>
                    <li>
                        SNP dan RASIO NG menerima desimal koma atau titik tanpa pemisah ribuan. USE menerima desimal koma
                        atau titik; teks berformat Indonesia dengan pemisah ribuan juga diterima, misalnya
                        1.234.567,1234. Nilai USE mempertahankan hingga 14 angka desimal dan tidak dibulatkan saat import.
                    </li>
                    <li>Baris dengan seluruh data BOM yang sama digabung dan disimpan sekali; USE tidak dijumlahkan. Identitas sama dengan data lainnya berbeda tetap perlu dikoreksi.</li>
                    <li>SOURCE wajib LOCAL atau IMPORT.</li>
                    <li>Tidak perlu rencana aktif, periode, forecast, atau kebutuhan material bulanan.</li>
                    <li>Kolom tambahan dari file lama tetap diarsipkan sebagai sumber.</li>
                    <li>SO.Erp No dicocokkan dengan BOM.PART NO FG ERP.</li>
                </ul>
            </x-card>
        </div>
    </div>
@endsection
