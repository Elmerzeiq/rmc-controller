@extends('layouts.app')
@section('title', 'Input Calculation Import')
@section('content')
    @php($format = [\App\Services\ImportCalculationFormula::class, 'format'])
    <x-page-header section="Calculation Import" title="Input stok awal dan target level" :subtitle="$row['part_no_erp'] . ' · ' . ($row['unit'] ?? 'Tanpa UNIT')">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp']]) }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">
        <strong>{{ $period->month->translatedFormat('F Y') }}</strong>
        <div>Forecast bulan ini: {{ $format($row['forecast']) }} · Forecast bulan berikutnya: {{ $format($row['next_forecast']) }} · SNP: {{ $format($row['snp']) }}</div>
        <div>Contoh target 1,5 berarti stock end minimal mencukupi 1,5 kali forecast bulan berikutnya. Plan dibulatkan ke atas sesuai kelipatan SNP.</div>
        @if ($row['target_month'] && $row['target_month'] !== $period->month->format('Y-m-d'))
            <div>Target saat ini mengikuti input {{ \Carbon\Carbon::parse($row['target_month'])->translatedFormat('F Y') }}.</div>
        @endif
    </div>
    <form method="POST" action="{{ route('calculation-import.store') }}" class="card">
        @csrf
        <input type="hidden" name="period" value="{{ $period->id }}" />
        <input type="hidden" name="material_key" value="{{ $row['material_key'] }}" />
        <input type="hidden" name="revision" value="{{ $revision }}" />
        <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
        <div class="card-body">
            @error('revision')<x-alert type="warning">{{ $message }}</x-alert>@enderror
            @error('material_key')<x-alert type="warning">{{ $message }}</x-alert>@enderror
            <div class="row g-3">
                <div class="col-md-6">
                    @if ($row['opening_auto'])
                        <label class="form-label" for="opening_stock">Stock end {{ $period->month->copy()->subMonth()->translatedFormat('F Y') }} · otomatis</label>
                        <input class="form-control" id="opening_stock" value="{{ $format($row['opening_stock']) }}" readonly />
                        <div class="form-text">Mengikuti stock end bulan sebelumnya. Ubah stok atau target pada bulan sumber untuk menghitung ulang.</div>
                        @error('opening_stock')<div class="text-danger small">{{ $message }}</div>@enderror
                    @else
                        <x-form.input name="opening_stock" label="Stock end bulan sebelumnya" inputmode="decimal" maxlength="21"
                            :value="$row['input']?->opening_stock" help="Isi stok awal untuk memulai perhitungan material ini. Isi 0 jika nol; kosong berarti belum tersedia." />
                    @endif
                </div>
                <div class="col-md-6">
                    <x-form.input name="target_level" label="Target level stok (bulan)" inputmode="decimal" maxlength="13"
                        :value="$row['target_level']" help="Target berlaku mulai bulan ini sampai ada target baru. Kosongkan untuk mengikuti target sebelumnya jika tersedia." />
                </div>
            </div>
            <div class="form-text mt-3">Gunakan titik atau koma desimal tanpa pemisah ribuan. Input stok awal tidak ditimpa oleh proyeksi otomatis bulan berikutnya.</div>
        </div>
        <div class="card-footer d-flex gap-2">
            <button class="btn btn-primary" type="submit">Simpan &amp; hitung</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp']]) }}">Batal</a>
        </div>
    </form>
@endsection
