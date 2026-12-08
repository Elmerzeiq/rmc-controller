@extends('layouts.app')
@section('title', 'Detail BOM')
@section('content')
    <x-page-header
        :title="$bom->part_no_fg_erp . ' → ' . $bom->part_no_erp"
        section="Master BOM"
        :subtitle="'Sumber ' . $bom->source"
    >
        <a class="btn btn-light" href="{{ route('bom.index', []) }}">Kembali</a>
        @can('master.manage')
            @if ($bom->is_current && $bom->is_active)
                <a class="btn btn-primary" href="{{ route('bom.edit', $bom) }}">Edit BOM</a>
                <form method="POST" action="{{ route('bom.deactivate-preview', $bom) }}">
                    @csrf
                    <button class="btn btn-light text-danger" type="submit">Preview nonaktifkan</button>
                </form>
            @endif
        @endcan
        @can('admin')
            <form
                method="POST"
                action="{{ route('bom.destroy', $bom) }}"
                data-confirm="Hapus permanen BOM {{ $bom->part_no_fg_erp }} → {{ $bom->part_no_erp }} ({{ $bom->source }})? Penghapusan master aktif memengaruhi perhitungan seluruh periode."
            >
                @csrf
                @method('DELETE')
                <input type="hidden" name="revision" value="{{ $masterRevision }}" />
                <input type="hidden" name="confirmed" value="1" />
                <button class="btn btn-outline-danger" type="submit">
                    <i class="bi bi-trash"></i>
                    Hapus BOM
                </button>
            </form>
        @endcan
    </x-page-header>
    <x-card title="Atribut sumber">
        <dl class="row mb-0">
            @foreach (\App\Services\ExcelHeaderMapper::BOM as $header => $field)
                <dt class="col-6 text-secondary small mb-2">{{ $header }}</dt>
                <dd class="col-6 small mb-2">
                    @if ($field === 'price')
                        {{ $bom->price === null ? '—' : 'Rp ' . \App\Models\BomMaster::formatPrice($bom->price) }}
                        @if ($bom->price !== null && $bom->unit)
                            <span class="text-secondary">/ {{ $bom->unit }}</span>
                        @endif
                    @elseif ($field === 'snp')
                        @integer($bom->snp)
                    @elseif ($field === 'ukuran_material')
                        @integer($bom->ukuran_material)
                    @elseif ($field === 'use')
                        {{ \App\Models\BomMaster::formatUse($bom->use) }}
                    @elseif ($field === 'rasio_ng')
                        @number($bom->rasio_ng)
                    @elseif ($field === 'validasi_so')
                        <x-status-badge :status="$bom->validasi_so" />
                    @else
                        {{ $bom->$field ?? '—' }}
                    @endif
                </dd>
            @endforeach
        </dl>
        <div class="border-top mt-3 pt-3">
            <x-status-badge :status="$bom->is_current && $bom->is_active ? 'active' : 'inactive'" />
            <a class="small ms-3" href="{{ route('imports.bom.show', $bom->batch) }}">
                Lihat impor sumber
            </a>
        </div>
    </x-card>
    <div class="panel-note mt-4">
        Master aktif dipakai ulang oleh seluruh periode bulanan. Kebutuhan material = qty SO × USE, lalu dikali RASIO NG
        jika terisi dan bukan nol. VALIDASI SO mengikuti data SO aktif pada rencana aktif {{ $planning?->name ?? 'yang dipilih' }}.
    </div>
@endsection
