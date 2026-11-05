@extends('layouts.app')
@section('title', 'Target level stok Import')
@section('content')
    <x-page-header section="Calculation Import" title="Target level stok per kategori" subtitle="Target cakupan stok akhir terhadap forecast bulan berikutnya.">
        <a class="btn btn-light" href="{{ route('calculation-import.index', array_filter(['period' => $period?->id])) }}">Kembali</a>
    </x-page-header>
    <div class="panel-note mb-3">Contoh: target 1,5 berarti end stock minimal sebesar 1,5 × forecast bulan berikutnya. Pengaturan berlaku untuk perhitungan material IMPORT pada kategori tersebut.</div>
    @if ($categories->isNotEmpty())
        <form method="POST" action="{{ route('calculation-import.targets.update') }}" class="card">
            @csrf
            @method('PUT')
            @if ($period)<input type="hidden" name="period" value="{{ $period->id }}" />@endif
            <input type="hidden" name="revision" value="{{ $state->revision }}" />
            <input type="hidden" name="planning_revision" value="{{ $planning->revision }}" />
            <div class="card-body">
                <div class="row g-3">
                    @foreach ($categories as $category)
                        <div class="col-md-6 col-lg-4">
                            <x-form.input :name="'targets[' . $category->id . ']'" :label="$category->name . ' (bulan)'" :value="$targets->get($category->id)?->target_level" inputmode="decimal" placeholder="Contoh: 1,5" />
                        </div>
                    @endforeach
                </div>
                <div class="form-text">Kosong berarti target belum ditentukan. Nilai 0 tetap merupakan target nol.</div>
            </div>
            <div class="card-footer">
                <button class="btn btn-primary" type="submit">Simpan target</button>
            </div>
        </form>
    @else
        <x-empty-state icon="tags" title="Belum ada kategori" message="Tambahkan kategori di Master Kategori atau melalui BOM Master untuk mengatur target level stok." />
    @endif
@endsection
