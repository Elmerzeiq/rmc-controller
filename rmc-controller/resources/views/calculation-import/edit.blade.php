@extends('layouts.app')
@section('title', 'Edit target level stok')
@section('content')
    @php
        $format = [\App\Services\ImportCalculationFormula::class, 'format'];
        $formatForecast = [\App\Services\ImportCalculationFormula::class, 'formatInteger'];
        $backUrl = route('calculation-import.index', ['period' => $period->id, 'q' => $row['part_no_erp'], 'source' => $source ?? '']);
    @endphp
    <x-page-header section="Calculation Material" title="Edit target level stok" :subtitle="$row['part_no_erp'].' · '.($row['unit'] ?? 'Tanpa UNIT').' · '.$row['source']">
        <a class="btn btn-light" href="{{ $backUrl }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">
        <strong>{{ $period->month->translatedFormat('F Y') }}</strong>
        <div>Forecast bulan ini {{ $formatForecast($row['forecast']) }} · Forecast bulan berikutnya {{ $formatForecast($row['next_forecast']) }} · SNP {{ $format($row['snp']) }}</div>
        <div>Contoh target 1.5 berarti stok akhir minimal mencukupi 1.5 kali forecast bulan berikutnya.</div>
    </div>
    @if ($locked)
        <x-alert type="warning">Material terkait bulan yang sudah ditutup. Buka kembali penutupan terkait sebelum mengubah target.</x-alert>
    @else
        <form method="POST" action="{{ route('calculation-import.store') }}" class="card">
            @csrf
            <input type="hidden" name="source" value="{{ $source ?? '' }}" />
            <input type="hidden" name="period" value="{{ $period->id }}" />
            <input type="hidden" name="material_key" value="{{ $row['material_key'] }}" />
            <input type="hidden" name="revision" value="{{ $revision }}" />
            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
            <div class="card-body">
                @foreach (['revision', 'planning_revision', 'period', 'material_key', 'source', 'closing'] as $field)
                    @error($field)<x-alert type="warning">{{ $message }}</x-alert>@enderror
                @endforeach
                <div class="row">
                    <div class="col-md-6">
                        <x-form.input name="target_level" label="Target level stok" inputmode="decimal" maxlength="13"
                            :value="$row['target_level']" help="Gunakan titik atau koma desimal. Kosongkan untuk menghapus target bulan ini." />
                    </div>
                </div>
            </div>
            <div class="card-footer d-flex gap-2">
                <button class="btn btn-primary" type="submit">Simpan &amp; hitung</button>
                <a class="btn btn-light" href="{{ $backUrl }}">Batal</a>
            </div>
        </form>
    @endif
@endsection
