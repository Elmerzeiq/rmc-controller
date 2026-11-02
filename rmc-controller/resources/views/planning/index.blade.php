@extends('layouts.app')
@section('title', 'Planning cycle')
@section('content')
    <x-page-header title="Planning cycle" subtitle="Setiap siklus memiliki periode dan versi sales order tersendiri.">
        @can('planning.manage')
            <a class="btn btn-primary" href="{{ route('cycles.create') }}">
                <i class="bi bi-plus-lg"></i>
                Buat siklus
            </a>
        @endcan
    </x-page-header>
    <div class="card">
        @if ($cycles->count())
            <x-table>
                <thead>
                    <tr>
                        <th>Nama siklus</th>
                        <th>Base Month</th>
                        <th>Bulan akhir</th>
                        <th>Periode</th>
                        <th>Status</th>
                        <th>Pembuat</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($cycles as $cycle)
                        <tr>
                            <td class="fw-semibold">{{ $cycle->name }}</td>
                            <td>{{ $cycle->base_month->format('M Y') }}</td>
                            <td>{{ $cycle->end_month->format('M Y') }}</td>
                            <td>{{ $cycle->periods_count }} bulan</td>
                            <td><x-status-badge :status="$cycle->is_active ? 'active' : 'inactive'" /></td>
                            <td>{{ $cycle->creator->name }}</td>
                            <td>
                                <div class="d-flex gap-2 flex-wrap">
                                    <a class="btn btn-light btn-sm" href="{{ route('cycles.show', $cycle) }}">
                                        Detail
                                        <i class="bi bi-arrow-up-right"></i>
                                    </a>
                                    @can('planning.manage')
                                        <a class="btn btn-outline-primary btn-sm" href="{{ route('cycles.edit', $cycle) }}">
                                            <i class="bi bi-pencil"></i>
                                            Edit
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
                                            <button class="btn btn-outline-danger btn-sm" type="submit">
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
            <x-pagination :records="$cycles" />
        @else
            <x-empty-state
                icon="calendar3"
                title="Belum ada planning cycle"
                message="Buat siklus atau pilih mode siklus baru saat mengimpor SO."
            />
        @endif
    </div>
@endsection
