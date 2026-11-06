@extends('layouts.app')
@section('title', 'Input level stok')
@section('content')
    <x-page-header section="Calculation Import" title="Input level stok" subtitle="Atur target level stok untuk material dan bulan yang dipilih.">
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period?->id]) }}">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>Kembali
        </a>
    </x-page-header>
    <div class="card ci-level-form">
        <div class="ci-form-heading">
            <span class="ci-form-icon"><i class="bi bi-sliders" aria-hidden="true"></i></span>
            <div>
                <h2>Target level stok</h2>
                <p>Target baru berlaku mulai bulan yang dipilih.</p>
            </div>
        </div>
        @if ($periods->isEmpty() || $materials->isEmpty())
            <div class="card-body">
                <x-alert type="info">Tambahkan bulan forecast melalui SO dan material IMPORT pada BOM terlebih dahulu.</x-alert>
            </div>
        @else
            <form method="POST" action="{{ route('calculation-import.store') }}" data-import-level-form>
                @csrf
                <input type="hidden" name="revision" value="{{ $revision }}" />
                <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label class="form-label" for="level_period">Bulan <span class="text-danger">*</span></label>
                        <select class="form-select @error('period') is-invalid @enderror" id="level_period" name="period" required>
                            @foreach ($periods as $option)
                                <option value="{{ $option->id }}" @selected((string) old('period', $period?->id) === (string) $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                            @endforeach
                        </select>
                        @error('period')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="level_material">PART NO ERP <span class="text-danger">*</span></label>
                        <select class="form-select @error('material_key') is-invalid @enderror" id="level_material" name="material_key" required>
                            <option value="">Pilih PART NO ERP</option>
                            @foreach ($materials as $material)
                                <option value="{{ $material['material_key'] }}" @selected(old('material_key') === $material['material_key'])>{{ $material['part_no_erp'] }} · {{ $material['unit'] ?? 'Tanpa UNIT' }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Satuan membantu membedakan material dengan kode ERP yang sama.</div>
                        @error('material_key')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <x-form.input name="target_level" label="Level stok (bulan)" inputmode="decimal" maxlength="13" required
                        placeholder="Contoh: 1,5" help="Target 1,5 berarti stok akhir mencukupi 1,5 kali forecast bulan berikutnya. Gunakan titik atau koma desimal." />
                    <div class="ci-form-note"><i class="bi bi-info-circle" aria-hidden="true"></i>Stok awal yang sudah tersimpan dan penerusan stok antarbulan tetap digunakan. Plan serta estimasi stok akhir dihitung ulang setelah target disimpan.</div>
                </div>
                <div class="card-footer d-flex gap-2 justify-content-end">
                    <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period?->id]) }}">Batal</a>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-check2" aria-hidden="true"></i>Simpan level stok</button>
                </div>
            </form>
        @endif
    </div>
@endsection
