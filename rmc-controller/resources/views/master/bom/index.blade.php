@extends('layouts.app')
@section('title', 'Master BOM')
@section('content')
    <x-page-header
        title="Master BOM"
        section="Master data"
        subtitle="Satu FG memiliki banyak material. Komposisi dan USE berlaku untuk seluruh periode bulanan."
    >
        <a class="btn btn-light" href="{{ route('bom.index', [...request()->except('page'), 'export' => 1]) }}">
            Export Excel
        </a>
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('imports.bom.index') }}">Import BOM</a>
        @endcan
        @can('import.view')
            <a class="btn btn-light" href="{{ route('imports.bom.history') }}">Riwayat Import BOM</a>
        @endcan
        @can('master.manage')
            <a class="btn btn-primary" href="{{ route('bom.create') }}">Tambah BOM</a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            @if ($columnFilters)
                <input type="hidden" name="filters" value="{{ json_encode($columnFilters) }}" />
            @endif

            <div>
                <label class="form-label" for="source">SOURCE</label>
                <select class="form-select" id="source" name="source">
                    <option value="">Semua sumber</option>
                    @foreach (['LOCAL', 'IMPORT'] as $s)
                        <option value="{{ $s }}" @selected(request('source') === $s)>{{ $s }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="form-label" for="active">Versi</label>
                <select class="form-select" id="active" name="active">
                    <option value="1">Master aktif</option>
                    <option value="0" @selected(request('active') === '0')>Nonaktif / historis</option>
                </select>
            </div>
            <div class="filter-grow">
                <label class="form-label" for="q">FG / material / supplier</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="Cari kode, nama material, spesifikasi, atau supplier"
                />
            </div>
            <x-pagination :records="$records" controls />
            <button class="btn btn-primary" type="submit">Terapkan</button>
        </form>
        @if ($records->count() || $columnFilters)
            <x-table-column-filters :server="['columns' => $columnOptions, 'filters' => $columnFilters, 'total' => $records->total()]">
                <x-table :columns="['_number' => 'No', ...array_flip(\App\Services\ExcelHeaderMapper::BOM), '_actions' => 'Aksi']" :sortable="array_diff(array_values(\App\Services\ExcelHeaderMapper::BOM), ['validasi_so'])" default-sort="part_no_fg_erp" data-bom-master-table>
                    <tbody>
                        @foreach ($records as $bom)
                            <tr>
                                <td class="table-row-number" data-row-number>{{ $records->firstItem() + $loop->index }}</td>
                                @foreach (\App\Services\ExcelHeaderMapper::BOM as $header => $field)
                                    <td
                                        @class([
                                            'code fw-semibold' => in_array($field, ['part_no_fg_erp', 'part_no_erp'], true),
                                            'numeric' => in_array($field, ['price', 'snp', 'use', 'rasio_ng', 'ukuran_material'], true),
                                            'wrap' => in_array($field, ['part_name', 'specification'], true)
                                        ])
                                    >
                                        @if ($field === 'price')
                                            @if ($bom->price !== null)
                                                <span data-column-value>Rp {{ \App\Models\BomMaster::formatPrice($bom->price) }}</span>
                                                @if ($bom->unit)
                                                    <span class="d-block small text-secondary">/ {{ $bom->unit }}</span>
                                                @endif
                                            @else
                                                —
                                            @endif
                                        @elseif ($field === 'snp')
                                            @integer($bom->snp)
                                        @elseif ($field === 'ukuran_material')
                                            @integer($bom->ukuran_material)
                                        @elseif ($field === 'use')
                                            {{ \App\Models\BomMaster::formatUse($bom->use) }}
                                        @elseif ($field === 'rasio_ng')
                                            @number($bom->rasio_ng)
                                        @elseif (in_array($field, ['part_name', 'specification'], true))
                                            <span class="d-block" style="max-width: 320px; white-space: pre-line; overflow-wrap: anywhere">{{ $bom->$field ?? '—' }}</span>
                                        @elseif (in_array($field, ['source', 'validasi_so'], true))
                                            <x-status-badge :status="$bom->$field" />
                                        @else
                                            {{ $bom->$field ?? '—' }}
                                        @endif
                                    </td>
                                @endforeach
                                <td>
                                    <div class="d-flex gap-1">
                                        <a class="btn btn-light btn-sm" href="{{ route('bom.show', ['bom' => $bom, ]) }}">Detail</a>
                                        @can('master.manage')
                                            @if ($bom->is_current && $bom->is_active)
                                                <a class="btn btn-light btn-sm" href="{{ route('bom.edit', $bom) }}">
                                                    Edit
                                                </a>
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
                                                <button
                                                    class="btn btn-outline-danger btn-sm"
                                                    type="submit"
                                                    aria-label="Hapus BOM {{ $bom->part_no_fg_erp }} ke {{ $bom->part_no_erp }}"
                                                >
                                                    <i class="bi bi-trash"></i>
                                                    Hapus
                                                </button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
            </x-table-column-filters>
            <x-pagination :records="$records" detailed />
        @else
            <x-empty-state
                icon="diagram-3"
                title="Belum ada master BOM pada filter ini"
                message="Import atau input data BOM untuk menyiapkan kebutuhan material."
            />
        @endif
    </div>
    <div class="panel-note mt-3">
        Kebutuhan material dihitung dari qty SO × USE, lalu dikali RASIO NG jika terisi dan bukan nol, dan dijumlahkan
        per material dan SOURCE. BOM tidak perlu diimpor ulang setiap bulan. Perubahan master memengaruhi perhitungan aktif semua periode.
        VALIDASI SO otomatis: OK jika FG memiliki SO aktif pada rencana aktif {{ $planning?->name ?? 'yang dipilih' }},
        CEK jika belum ada. Semua baris material dengan PART NO FG ERP yang sama mengikuti status FG tersebut.
        HARGA ditampilkan dalam Rupiah per UNIT material.
    </div>
@endsection
