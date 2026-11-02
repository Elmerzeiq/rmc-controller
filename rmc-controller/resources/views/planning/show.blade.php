@extends('layouts.app')
@section('title', $cycle->name)
@section('content')
    <x-page-header
        :title="$cycle->name"
        section="Planning cycle"
        :subtitle="$cycle->base_month->format('M Y') . ' — ' . $cycle->end_month->format('M Y')"
    >
        <a class="btn btn-light" href="{{ route('cycles.index') }}">Semua siklus</a>
        @can('planning.manage')
            <a class="btn btn-primary" href="{{ route('cycles.edit', $cycle) }}">
                <i class="bi bi-pencil"></i>
                Edit siklus
            </a>
        @endcan
        @can('admin')
            <form
                method="POST"
                action="{{ route('cycles.destroy', $cycle) }}"
                data-confirm="{{ 'Hapus planning cycle ' . $cycle->name . ' beserta seluruh periode dan arsip SO-nya? Siklus hanya bisa dihapus jika tidak ada SO aktif. Riwayat impor dan file sumber tetap tersedia.' }}"
            >
                @csrf
                @method('DELETE')
                <input type="hidden" name="revision" value="{{ $cycle->revision }}" />
                <input type="hidden" name="confirmed" value="1" />
                <button class="btn btn-outline-danger" type="submit">
                    <i class="bi bi-trash"></i>
                    Hapus siklus
                </button>
            </form>
        @endcan
    </x-page-header>
    <x-card title="Periode bulanan" class="mb-4">
        <div class="period-strip">
            @foreach ($cycle->periods->sortBy('month') as $p)
                <span class="period-chip">
                    {{ $p->month->format('M Y') }}
                    @if ($loop->first)
                        <span class="badge badge-soft-teal ms-2">BASE</span>
                    @endif
                </span>
            @endforeach
        </div>
        <div class="d-flex gap-2 flex-wrap mt-4">
            @can('import.manage')
                <a class="btn btn-light" href="{{ route('imports.so.index', ['cycle' => $cycle->id]) }}">Import SO</a>
                <a class="btn btn-light" href="{{ route('imports.bom.index') }}">Import BOM</a>
            @endcan
            @can('import.view')
                <a class="btn btn-outline-primary" href="{{ route('sales-orders.index', ['cycle' => $cycle->id]) }}">
                    Data SO
                </a>
                <a class="btn btn-outline-primary" href="{{ route('bom-conversion.index', ['cycle' => $cycle->id]) }}">
                    BOM Conversion
                </a>
            @endcan
        </div>
    </x-card>
    <div class="card">
        <div class="card-header">Batch dalam siklus ini</div>
        @if ($batches->count())
            <x-table>
                <thead>
                    <tr>
                        <th>File</th>
                        <th>Jenis</th>
                        <th>Periode</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($batches as $b)
                        <tr>
                            <td>{{ $b->filename }}</td>
                            <td>{{ $b->type }}</td>
                            <td>{{ $b->base_month?->format('M Y') }} — {{ $b->end_month?->format('M Y') }}</td>
                            <td><x-status-badge :status="$b->status" /></td>
                            <td>
                                <a
                                    class="btn btn-light btn-sm"
                                    href="{{ route('imports.' . strtolower($b->type) . '.show', $b) }}"
                                >
                                    Detail
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$batches" />
        @else
            <x-empty-state
                title="Belum ada data sumber"
                message="Siapkan master BOM, lalu unggah SO untuk periode siklus ini."
            />
        @endif
    </div>
@endsection
