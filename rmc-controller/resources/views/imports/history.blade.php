@extends('layouts.app')
@section('title', 'Riwayat import ' . $type)
@section('content')
    <x-page-header
        :title="'Riwayat import ' . $type"
        section="Data sumber"
        subtitle="Seluruh batch, preview, commit, dan versi terdahulu tersimpan untuk ditelusuri."
    >
        @can('import.manage')
            <a class="btn btn-primary" href="{{ route($routeKey . '.index') }}">
                <i class="bi bi-plus-lg"></i>
                {{ $type === 'SO' ? 'Input SO' : 'Import ' . $type }}
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label class="form-label" for="q">Nama file</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="Cari file sumber…"
                />
            </div>
            <div>
                <label class="form-label" for="status">Status</label>
                <select class="form-select" name="status" id="status">
                    <option value="">Semua status</option>
                    @foreach (['preview', 'invalid', 'committed', 'partially_superseded', 'superseded', 'failed'] as $status)
                        <option @selected(request('status') === $status)>{{ $status }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-primary" type="submit">Terapkan</button>
        </form>
        @if ($batches->count())
            <x-table>
                <thead>
                    <tr>
                        <th>File sumber</th>
                        <th>Siklus</th>
                        <th>Periode</th>
                        <th>Mode</th>
                        <th>Status</th>
                        <th class="numeric">Valid / gagal</th>
                        <th>Pengguna</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($batches as $batch)
                        <tr>
                            <td class="wrap">
                                <div class="fw-semibold text-break">{{ $batch->filename }}</div>
                                <div class="small text-secondary mt-1">
                                    {{ $batch->created_at->format('d M Y H:i') }}
                                </div>
                            </td>
                            <td>
                                {{
                                    $batch->mode === 'master'
                                        ? 'Seluruh siklus'
                                        : $batch->cycle?->name ?? ($batch->cycle_name ?? '—')
                                }}
                            </td>
                            <td>
                                {{
                                    $batch->mode === 'master'
                                        ? 'Master tetap'
                                        : $batch->base_month?->format('M Y') . ' — ' . $batch->end_month?->format('M Y')
                                }}
                            </td>
                            <td>
                                {{
                                    ['upsert' => 'Tambah/perbarui SO', 'revise' => 'Revisi seluruh SO'][$batch->mode]
                                        ?? $batch->mode
                                }}
                            </td>
                            <td><x-status-badge :status="$batch->status" /></td>
                            <td class="numeric">
                                <span class="text-success">{{ $batch->valid_rows }}</span>
                                /
                                <span class="text-danger">{{ $batch->failed_rows }}</span>
                            </td>
                            <td>{{ $batch->user->name }}</td>
                            <td>
                                <a class="btn btn-light btn-sm" href="{{ route($routeKey . '.show', $batch) }}">
                                    Detail
                                    <i class="bi bi-arrow-up-right"></i>
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$batches" />
        @else
            <x-empty-state
                icon="clock-history"
                title="Belum ada riwayat import"
                message="Preview dan hasil impor Anda akan tercatat di sini."
            />
        @endif
    </div>
@endsection
