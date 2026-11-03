@extends('layouts.app')
@section('title', 'Input SO')
@section('content')
    @php
        $selectedCycleId = old('planning_cycle_id', request('cycle', $cycles->first()?->id));
    @endphp
    <x-page-header
        title="Input SO"
        section="Data SO"
        subtitle="Import Excel: pilih bulan forecast, lalu unggah SO dan periksa preview."
    >
        @can('import.view')
            <a class="btn btn-light" href="{{ route('sales-orders.index', request('cycle') ? ['cycle' => request('cycle')] : []) }}">
                <i class="bi bi-table"></i>
                Data SO
            </a>
        @endcan
        @if ($hasSoExample ?? false)
            <a class="btn btn-primary" href="{{ route('imports.so.example') }}">
                <i class="bi bi-download"></i>
                Unduh contoh SO terisi
            </a>
        @endif
        <a class="btn btn-light" href="{{ route('imports.so.history') }}">
            <i class="bi bi-clock-history"></i>
            Riwayat import
        </a>
    </x-page-header>

    <x-so-input-method active="import" :cycle-id="$selectedCycleId" />

    <form
        method="POST"
        enctype="multipart/form-data"
        action="{{ route('imports.so.preview') }}"
        data-import-form
        data-default-single-month
    >
        @csrf
        <div class="row g-4">
            <div class="col-xl-8">
                <x-card>
                    <div class="step-label">
                        <span class="step-number">1</span>
                        Pilih bulan forecast
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <x-form.month-picker
                                name="base_month"
                                label="Bulan forecast"
                                :value="request('base_month')"
                            />
                        </div>
                        <div class="col-md-6">
                            <x-form.month-picker
                                name="end_month"
                                label="Bulan akhir forecast (opsional)"
                                :value="request('end_month')"
                                :required="false"
                            />
                            <div class="form-text mb-3">
                                Untuk satu bulan, gunakan bulan yang sama. Hanya bulan dalam rentang forecast yang
                                diimpor; kolom bulan di luar rentang otomatis diabaikan.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <x-form.select
                                name="mode"
                                label="Mode import"
                                :options="[
                                    'upsert' => 'Tambah/perbarui SO',
                                    'new' => 'Buat siklus baru',
                                    'continue' => 'Lanjut periode baru',
                                    'revise' => 'Revisi seluruh SO pada bulan terpilih',
                                ]"
                                :value="$cycles->isNotEmpty() ? 'upsert' : 'new'"
                                :placeholder="null"
                                required
                            />
                        </div>
                        <div class="col-md-6" data-existing-cycle>
                            <x-form.select
                                name="planning_cycle_id"
                                label="Planning cycle"
                                :options="$cycles->pluck('name', 'id')->all()"
                                :value="$selectedCycleId"
                            />
                        </div>
                        <div class="col-md-6" data-new-cycle>
                            <x-form.input
                                name="cycle_name"
                                label="Nama siklus baru"
                                placeholder="Nama siklus perencanaan"
                                maxlength="255"
                            />
                        </div>
                    </div>
                    <div class="panel-note">
                        <strong>Tambah/perbarui SO:</strong>
                        hanya menyimpan SO dan qty bulan yang diisi pada file. SO lain tetap tersimpan;
                        sel kosong dilewati dan 0 disimpan sebagai qty nol. Rentang siklus melebar otomatis.
                        <strong>Siklus baru:</strong> membuat kelompok rencana terpisah.
                        <strong>Lanjut:</strong> menambah bulan berurutan.
                        <strong>Revisi seluruh SO:</strong> mengganti seluruh data pada bulan terpilih,
                        termasuk mengeluarkan SO yang tidak ada di file. Versi sebelumnya tetap tersimpan.
                    </div>
                </x-card>

                <x-card class="mt-4">
                    <div class="step-label">
                        <span class="step-number">2</span>
                        Upload workbook Excel
                    </div>
                    <div class="small text-secondary mb-3" data-upload-hint>
                        <i class="bi bi-lock me-1"></i>
                        Pilih bulan forecast dan lengkapi siklus di langkah 1 untuk membuka upload.
                    </div>
                    <fieldset data-upload-fields disabled>
                        <div class="upload-zone mb-3">
                            <i class="bi bi-file-earmark-arrow-up"></i>
                            <h2 class="h6 mt-3">Unggah sumber SO</h2>
                            <p class="small text-secondary">
                                .xlsx atau .xls · maksimal {{ config('rmc.upload_max_kb') / 1024 }} MB ·
                                {{ number_format(config('rmc.max_rows')) }} baris
                            </p>
                            <input
                                type="file"
                                class="form-control"
                                name="file"
                                required
                                accept=".xlsx,.xls"
                                aria-label="File Excel SO"
                            />
                        </div>
                        <p class="form-text mb-3">Customer Code dan Customer Name mengikuti nilai pada file SO.</p>
                        <div class="form-check mb-4">
                            <input
                                type="checkbox"
                                class="form-check-input"
                                name="allow_duplicate"
                                id="allow_duplicate"
                                value="1"
                                @checked(old('allow_duplicate'))
                            />
                            <label class="form-check-label small" for="allow_duplicate">
                                Izinkan file yang sama untuk Tambah/perbarui SO atau Revisi seluruh SO
                            </label>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            <button class="btn btn-primary" type="submit">
                                <i class="bi bi-search"></i>
                                Periksa & preview
                            </button>
                            <a
                                class="btn btn-light"
                                data-template-link="{{ route('imports.so.template') }}"
                                href="#"
                                aria-label="Unduh template periode terpilih"
                            >
                                <i class="bi bi-download"></i>
                                Template SO bulan terpilih
                            </a>
                        </div>
                    </fieldset>
                </x-card>
            </div>

            <div class="col-xl-4">
                <x-card title="Panduan sumber">
                    <p class="small">
                        SO memakai <strong>7 kolom identitas</strong>: Customer Code, Customer Name, Destination,
                        Model Name, Model Code, PART NO., dan Erp No.
                    </p>
                    <p class="small">
                        Kolom qty ditambahkan setelah Erp No untuk setiap bulan forecast yang dipilih.
                        Unduh template setelah memilih bulan, lalu isi qty FG pada kolom bulan tersebut.
                    </p>
                    @can('import.view')
                        <p class="small">
                            Setelah konfirmasi import, buka
                            <a href="{{ route('bom-conversion.index') }}">BOM Conversion</a>
                            untuk melihat gabungan data SO, material BOM, dan kebutuhan material per bulan forecast.
                        </p>
                    @endcan
                    <p class="small">
                        Erp No harus cocok dengan PART NO FG ERP di master BOM.
                        Seluruh material FG dihitung menggunakan qty SO × USE.
                    </p>
                    <ul class="small text-secondary ps-3 mb-0" style="line-height: 1.9">
                        <li>Gunakan worksheet pertama dengan header pada baris 1.</li>
                        <li>Seluruh header identitas SO harus tersedia.</li>
                        <li>
                            Header bulan memakai format seperti <code>Nov-26</code> atau <code>2026-11</code>,
                            sesuai pilihan forecast.
                        </li>
                        <li>
                            Gunakan angka Excel atau desimal bertitik. Isi nol secara eksplisit bila qty memang nol.
                            Pada mode Tambah/perbarui SO, kosongkan bulan yang ingin dibiarkan tetap.
                        </li>
                        <li>Kolom tambahan dan nilai mentah tetap disimpan untuk audit.</li>
                        <li>File berformula harus sudah dihitung dan disimpan di Excel.</li>
                    </ul>
                </x-card>
            </div>
        </div>
    </form>
@endsection
