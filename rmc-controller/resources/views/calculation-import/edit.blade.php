@extends('layouts.app')
@section('title', 'Input Calculation Material')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Calculation Material" :title="$row['opening_editable'] ? 'Input stok awal dan level stok' : 'Edit level stok'" :subtitle="$row['part_no_erp'] . ' · ' . ($row['unit'] ?? 'Tanpa UNIT') . ' · ' . $row['source']">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp'], 'source' => $source ?? '']) }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">
        <strong>{{ $period->month->translatedFormat('F Y') }}</strong>
        <div>Forecast bulan ini: {{ $format($row['forecast']) }} · Forecast bulan berikutnya: {{ $format($row['next_forecast']) }} · SNP: {{ $format($row['snp']) }}</div>
        <div>Contoh target 1,5 berarti stock end minimal mencukupi 1,5 kali forecast bulan berikutnya. Plan dibulatkan ke atas sesuai kelipatan SNP.</div>
        @if ($row['opening_auto'])
            <div>Stok awal otomatis: {{ $format($row['opening_stock']) }}, mengikuti {{ $row['opening_from_actual'] ? 'On Hand A3 dari penutupan' : 'estimasi stok akhir' }} {{ $period->month->copy()->subMonth()->translatedFormat('F Y') }}. Cukup ubah target level stok di bawah.</div>
        @endif
        @if (! $row['opening_auto'] && ! $row['opening_editable'])
            <div>Saldo awal mengikuti bulan pertama {{ \Carbon\Carbon::parse($row['initial_month'])->translatedFormat('F Y') }}. Lengkapi forecast dan target agar stok akhir dapat diteruskan ke bulan ini.</div>
        @endif
        @if ($row['target_month'] && $row['target_month'] !== $period->month->format('Y-m-d'))
            <div>Target saat ini mengikuti input {{ \Carbon\Carbon::parse($row['target_month'])->translatedFormat('F Y') }}.</div>
        @endif
    </div>
    <form method="POST" action="{{ route('calculation-import.store') }}" class="card">
        @csrf
        <input type="hidden" name="source" value="{{ $source ?? '' }}" />
        <input type="hidden" name="period" value="{{ $period->id }}" />
        <input type="hidden" name="material_key" value="{{ $row['material_key'] }}" />
        <input type="hidden" name="revision" value="{{ $revision }}" />
        <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
        <div class="card-body">
            @error('revision')<x-alert type="warning">{{ $message }}</x-alert>@enderror
            @error('material_key')<x-alert type="warning">{{ $message }}</x-alert>@enderror
            <div class="row g-3">
                @if ($row['opening_editable'])
                    <div class="col-md-6">
                        <x-form.input name="opening_stock" :label="'Stok akhir ' . $period->month->copy()->subMonth()->translatedFormat('F Y')" inputmode="decimal" maxlength="21"
                            :value="$row['input']?->opening_stock" help="Saldo awal perhitungan bulan ini. Isi hanya pada bulan pertama; bulan berikutnya mengikuti estimasi stok akhir otomatis. Isi 0 jika nol; kosong berarti belum tersedia." />
                    </div>
                @endif
                <div class="col-md-6">
                    <x-form.input name="target_level" label="Target level stok (bulan)" inputmode="decimal" maxlength="13"
                        :value="$row['target_level']" help="Target berlaku mulai bulan ini sampai ada target baru. Kosongkan untuk mengikuti target sebelumnya jika tersedia." />
                </div>
            </div>
            <div class="form-text mt-3">Gunakan titik atau koma desimal tanpa pemisah ribuan. Perubahan target menghitung ulang plan dan estimasi stok akhir mulai bulan ini.</div>
        </div>
        <div class="card-footer d-flex gap-2">
            <button class="btn btn-primary" type="submit">Simpan &amp; hitung</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp'], 'source' => $source ?? '']) }}">Batal</a>
        </div>
    </form>
@endsection
