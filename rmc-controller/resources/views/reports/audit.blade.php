@extends('layouts.app')
@section('title', 'Audit aktivitas')
@section('content')
    <x-page-header
        title="Audit aktivitas"
        section="Monitoring"
        subtitle="Catatan perubahan master, impor SO/BOM, dan akun."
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
                                <details>
                                    <summary>Sebelum / sesudah</summary>
                                    <pre class="json-details mt-2">{{
                                        json_encode(
                                            ['before' => $log->before, 'after' => $log->after],
                                            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
                                        )
                                    }}</pre>
                                </details>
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
@endsection
