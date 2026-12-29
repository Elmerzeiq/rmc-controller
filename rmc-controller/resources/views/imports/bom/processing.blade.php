@extends('layouts.app')
@section('title', 'Proses import ' . $batch->type)
@section('content')
    <x-page-header :title="'Proses import ' . $batch->type" :section="'Import ' . $batch->type" :subtitle="$batch->filename">
        <a class="btn btn-light" href="{{ route($routeKey . '.history') }}">Riwayat</a>
    </x-page-header>
    <x-card>
        <div class="d-flex align-items-center gap-3 mb-3">
            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
            <x-status-badge :status="$batch->status" />
        </div>
        @if (in_array($batch->status, ['queued', 'commit_queued'], true))
            <p>Import menunggu giliran pemrosesan. Halaman ini akan diperbarui otomatis.</p>
        @elseif ($batch->status === 'processing')
            <p>File sedang diperiksa. {{ number_format($batch->total_rows) }} baris sudah dibaca.</p>
            <p>Setelah selesai, tinjau preview dan konfirmasi untuk menyimpan perubahan ke data {{ $batch->type }}.</p>
        @else
            <p>Hasil import sedang disimpan ke data {{ $batch->type }}. Tunggu sampai status selesai.</p>
        @endif
        <p class="text-secondary mb-3">Anda boleh meninggalkan halaman ini dan membuka hasilnya kembali melalui Riwayat.</p>
        <a class="btn btn-light" href="{{ route($routeKey . '.show', $batch) }}">Perbarui status</a>
    </x-card>
@endsection
@push('scripts')
    <script>setTimeout(() => window.location.reload(), 5000);</script>
@endpush
