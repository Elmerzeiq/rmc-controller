@extends('layouts.app')
@section('title', 'Proses import ' . $batch->type)
@section('content')
    <x-page-header :title="'Proses import ' . $batch->type" :section="'Import ' . $batch->type" :subtitle="$batch->filename">
        <a class="btn btn-light" href="{{ route($routeKey . '.history') }}">Riwayat</a>
    </x-page-header>
    @php
        $progress = $batch->summary['progress'] ?? [];
        $workerHealth = app(\App\Services\ImportProgressService::class)->health();
    @endphp
    <x-card>
        <div class="d-flex align-items-center gap-3 mb-3">
            <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
            <x-status-badge :status="$batch->status" />
        </div>
        @if (in_array($batch->status, ['queued', 'commit_queued'], true))
            <p>Import menunggu giliran pemrosesan. Halaman ini diperbarui otomatis.</p>
            @if ($workerHealth['recent'])
                <p class="text-secondary">Worker import terdeteksi baru-baru ini. File menunggu giliran diproses.</p>
            @elseif ($batch->updated_at->lt(now()->subMinute()))
                <x-alert type="warning">File belum mulai diproses dan sinyal worker terbaru belum terdeteksi. Pastikan worker import berjalan atau hubungi IT. Worker juga mungkin sedang menangani proses yang panjang.</x-alert>
            @endif
        @elseif ($batch->status === 'processing')
            @if (($progress['phase'] ?? null) === 'finalizing')
                <p>File selesai dibaca. Sedang mengelompokkan data, membandingkan perubahan, dan menyiapkan preview.</p>
            @else
                <p>File sedang dibaca dan divalidasi.</p>
                @if (isset($progress['read_sheet_rows'], $progress['total_sheet_rows']))
                    <p>Baris sheet diperiksa: {{ number_format($progress['read_sheet_rows']) }} dari {{ number_format($progress['total_sheet_rows']) }}.</p>
                @endif
            @endif
            <p>Baris data terbaca: {{ number_format($batch->total_rows) }}; valid: {{ number_format($batch->valid_rows) }}; bermasalah: {{ number_format($batch->failed_rows) }}.</p>
            <p class="text-secondary">Baris kosong atau kolom yang diabaikan tidak dihitung sebagai baris data.</p>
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
