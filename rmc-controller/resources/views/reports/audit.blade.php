@extends('layouts.app')
@section('title', 'Audit aktivitas')
@section('content')
    <x-page-header
        title="Audit aktivitas"
        section="Monitoring"
        subtitle="Satu baris per kegiatan. Buka rincian untuk melihat seluruh perubahan."
    />
    <div class="card">
        <form method="GET" class="filter-bar">
            <div class="filter-grow">
                <label for="q" class="form-label">Aktivitas</label>
                <input
                    class="form-control"
                    name="q"
                    id="q"
                    value="{{ request('q') }}"
                    placeholder="Contoh: import.commit"
                />
            </div>
            <button class="btn btn-primary" type="submit">Cari</button>
        </form>
        @if ($logs->count())
            <x-table>
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Pengguna</th>
                        <th>Aksi</th>
                        <th>Entitas</th>
                        <th>Rincian</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr>
                            <td>{{ $log->created_at->format('d M Y H:i:s') }}</td>
                            <td>{{ $log->user?->name ?? 'Sistem / CLI' }}</td>
                            <td><span class="badge badge-soft-blue">{{ $log->action }}</span></td>
                            <td>{{ class_basename($log->entity_type) }} - {{ $log->entity_id ?? '—' }}</td>
                            <td>
                                <a href="{{ route('audit.index', array_merge(request()->except(['details', 'detail_page']), ['details' => $log->id])).'#audit-details' }}" class="btn btn-sm btn-outline-primary">Rincian ({{ $log->activity_count }} catatan)</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$logs" />
        @else
            <x-empty-state title="Belum ada aktivitas untuk filter ini" />
        @endif
    </div>
    @if ($details)
        <div class="card mt-3" id="audit-details">
            <div class="card-header d-flex justify-content-between align-items-center">
                <strong>Rincian kegiatan ({{ $details->total() }} catatan)</strong>
                <a href="{{ route('audit.index', request()->except(['details', 'detail_page'])) }}" class="btn btn-sm btn-outline-secondary">Tutup rincian</a>
            </div>
            <x-table>
                <thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Entitas</th><th>Perubahan</th></tr></thead>
                <tbody>
                    @foreach ($details as $entry)
                        <tr>
                            <td>{{ $entry->created_at->format('d M Y H:i:s') }}</td>
                            <td>{{ $entry->user?->name ?? 'Sistem / CLI' }}</td>
                            <td>{{ $entry->action }}</td>
                            <td>{{ class_basename($entry->entity_type) }} - {{ $entry->entity_id ?? '—' }}</td>
                            <td><details><summary>Sebelum / sesudah</summary>
                                <pre class="json-details mt-2">{{ json_encode(['before' => $entry->before, 'after' => $entry->audit_after], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                            </details></td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            <x-pagination :records="$details" />
        </div>
    @endif
@endsection
