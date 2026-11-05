@extends('layouts.app')
@section('title', 'Overview')
@section('content')
    <x-page-header title="SO & BOM overview" section="Workspace" subtitle="Satu rencana aktif untuk seluruh periode bulanan.">
        @can('import.manage')
            <a class="btn btn-light" href="{{ route('imports.bom.index') }}">Import BOM</a>
            <a class="btn btn-primary" href="{{ route('sales-orders.create') }}">Input SO</a>
        @endcan
    </x-page-header>
    <div class="row g-3 mb-4">
        @foreach ([['materials', 'Material aktif', 'layers'], ['fgs', 'Part finished goods', 'box-seam'], ['local', 'Material LOCAL', 'geo-alt'], ['import', 'Material IMPORT', 'globe2']] as [$key, $label, $icon])
            <div class="col-sm-6 col-xl-3"><x-summary-card :label="$label" :value="$counts[$key]" :icon="$icon" /></div>
        @endforeach
    </div>
    <div class="row g-4 mb-4">
        <div class="col-xl-8">
            <x-card title="Rencana aktif">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span class="fw-semibold">{{ $periods->count() }} periode bulanan</span>
                    <span class="badge badge-soft-teal">{{ $soRowCount }} baris SO aktif</span>
                </div>
                @if ($periods->isNotEmpty())
                    <div class="period-strip">
                        @foreach ($periods as $period)<span class="period-chip">{{ $period->month->format('M Y') }}</span>@endforeach
                    </div>
                @else
                    <p class="text-secondary mb-0">Siapkan master BOM, lalu input atau import SO untuk menambahkan periode pertama.</p>
                @endif
                @can('import.view')<a class="btn btn-light mt-3" href="{{ route('sales-orders.index') }}">Lihat Data SO</a>@endcan
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="Kesiapan SO & BOM">
                <div class="h3">{{ $issueCount }}</div>
                <p class="small text-secondary">FG tanpa BOM aktif dan bulan yang belum memiliki SO.</p>
                @can('import.view')<a class="btn btn-light" href="{{ route('bom-conversion.index') }}">BOM Conversion</a>@endcan
            </x-card>
        </div>
    </div>
    <x-card title="Aktivitas import terbaru">
        @if ($batches->isNotEmpty())
            <x-table>
                <thead><tr><th>File</th><th>Jenis</th><th>Periode</th><th>Status</th><th>Pengguna</th></tr></thead>
                <tbody>
                    @foreach ($batches as $batch)
                        <tr>
                            <td>@can('import.view')<a href="{{ route('imports.' . strtolower($batch->type) . '.show', $batch) }}">{{ $batch->filename }}</a>@else{{ $batch->filename }}@endcan</td>
                            <td>{{ $batch->type }}</td>
                            <td>{{ $batch->base_month?->format('M Y') ?? 'Master tetap' }}{{ $batch->end_month ? ' — ' . $batch->end_month->format('M Y') : '' }}</td>
                            <td><x-status-badge :status="$batch->status" /></td>
                            <td>{{ $batch->user->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @else
            <p class="text-secondary mb-0">Belum ada aktivitas import.</p>
        @endif
    </x-card>
@endsection
