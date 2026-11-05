@extends('layouts.app')
@section('title', 'Calculation Import')
@section('content')
    <x-page-header
        section="Perencanaan"
        title="Calculation Import"
        subtitle="Data material SOURCE IMPORT dari BOM Master aktif."
    >
        <a class="btn btn-outline-primary" href="{{ route('calculation-import.index', [...request()->only('q'), 'export' => 1]) }}">
            <i class="bi bi-download me-2"></i>Export Excel
        </a>
    </x-page-header>

    <div class="card mb-4">
        <form method="GET" class="filter-bar border-0" action="{{ route('calculation-import.index') }}">
            <div class="filter-grow">
                <label class="form-label" for="q">Cari material</label>
                <input
                    class="form-control"
                    id="q"
                    name="q"
                    value="{{ request('q') }}"
                    maxlength="255"
                    placeholder="Part no, nama, spek, status, supplier, kategori, atau unit"
                />
            </div>
            <button class="btn btn-primary" type="submit">Cari</button>
            <a class="btn btn-light" href="{{ route('calculation-import.index') }}">Reset</a>
        </form>
    </div>

    <div class="card">
        <div class="card-header">{{ $rows->total() }} baris material IMPORT</div>
            <x-table data-calculation-import-table>
                <thead>
                    <tr>
                        @foreach ($columns as $label => $field)
                            <th @class(['numeric' => in_array($field, ['snp', 'price'], true)])>{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $bom)
                        <tr>
                            @foreach ($columns as $field)
                                <td @class([
                                    'numeric' => in_array($field, ['snp', 'price'], true),
                                    'code' => in_array($field, ['part_no_erp', 'part_no_old'], true),
                                    'fw-semibold' => $field === 'part_no_erp',
                                    'wrap' => in_array($field, ['part_name', 'specification'], true),
                                ])>
                                    @if ($field === 'snp')
                                        @integer($bom->snp)
                                    @elseif ($field === 'price')
                                        {{ \App\Models\BomMaster::formatPrice($bom->price) ?? '—' }}
                                    @elseif (in_array($field, ['part_name', 'specification'], true))
                                        <span class="d-block" style="max-width: 320px; white-space: pre-line; overflow-wrap: anywhere">{{ $bom->$field ?? '—' }}</span>
                                    @else
                                        {{ $bom->$field ?? '—' }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ count($columns) }}" class="p-0">
                                <x-empty-state
                                    icon="globe2"
                                    :title="request()->filled('q') ? 'Material tidak ditemukan' : 'Belum ada material IMPORT'"
                                    :message="request()->filled('q') ? 'Coba kata pencarian lain.' : 'Tambahkan material dengan SOURCE IMPORT pada BOM Master untuk menampilkannya di sini.'"
                                />
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </x-table>
        @if ($rows->hasPages())
            <div class="card-footer">{{ $rows->links() }}</div>
        @endif
    </div>
@endsection
