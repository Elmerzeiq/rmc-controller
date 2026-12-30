@extends('layouts.app')
@section('title', 'Proses import ' . ($displayType ?? $batch->type))
@section('content')
    <x-page-header :title="'Proses import ' . ($displayType ?? $batch->type)" :section="'Import ' . ($displayType ?? $batch->type)" :subtitle="$batch->filename">
        <a class="btn btn-light" href="{{ $backUrl ?? route($routeKey . '.history') }}">Kembali</a>
    </x-page-header>
    <x-card>
        @if ($batch->status === 'failed')
            <x-alert type="error">{{ $batch->failure_message }}</x-alert>
            @isset($reprocessKind)
                <form method="POST" action="{{ route('imports.report.reprocess', ['kind' => $reprocessKind, 'batch' => $batch]) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Buat preview ulang</button>
                </form>
            @endisset
        @else
            <p id="import-message" role="status" aria-live="polite">Membaca checkpoint import...</p>
            <div class="progress mb-3" role="progressbar" aria-label="Progres import" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="import-progress">
                <div class="progress-bar" id="import-bar" style="width: 0%">0%</div>
            </div>
            <p id="import-counts"></p>
            <p class="text-secondary">Biarkan halaman ini terbuka selama proses. Jika koneksi terputus, buka kembali halaman ini untuk melanjutkan dari checkpoint terakhir. Setelah preview selesai, tinjau hasil dan konfirmasi penyimpanan.</p>
            <button type="button" class="btn btn-primary" id="import-resume" hidden>Lanjutkan import</button>
        @endif
    </x-card>
@endsection
@if ($batch->status !== 'failed')
@push('scripts')
<script>
(() => {
    const endpoint = @json(route('imports.chunks.step', $batch));
    const message = document.getElementById('import-message');
    const counts = document.getElementById('import-counts');
    const resume = document.getElementById('import-resume');
    let running = false;
    const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
    async function request(method, version) {
        const response = await fetch(endpoint, {
            method, credentials: 'same-origin',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
            ...(method === 'POST' ? {body: JSON.stringify({version})} : {})
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(body.errors ? Object.values(body.errors).flat().join(' ') : (body.message || 'Koneksi server terputus.'));
            error.retryable = response.status >= 500 || response.status === 409 || response.status === 429;
            throw error;
        }
        return body;
    }
    function render(state) {
        const labels = {reading: 'Membaca Excel, maksimal 500 baris per request.', validate: 'Memvalidasi seluruh data dan menyiapkan preview.', commit: 'Menyimpan hasil secara konsisten.'};
        message.textContent = labels[state.phase] || 'Memperbarui hasil import...';
        const bar = document.getElementById('import-bar');
        bar.style.width = state.percent + '%';
        bar.textContent = state.percent + '%';
        document.getElementById('import-progress').setAttribute('aria-valuenow', state.percent);
        counts.textContent = `Baris sheet dibaca: ${state.read} / ${state.total || '?'}; valid: ${state.valid}; gagal validasi: ${state.failed}.`;
    }
    async function run() {
        if (running) return;
        running = true;
        resume.hidden = true;
        let failures = 0;
        try {
            let state = await request('GET');
            while (true) {
                render(state);
                if (state.done) { window.location.reload(); return; }
                try {
                    // Await each POST. Never launch chunks in parallel.
                    state = await request('POST', state.version);
                    failures = 0;
                } catch (error) {
                    if (error.retryable === false || ++failures > 3) throw error;
                    message.textContent = 'Koneksi terganggu. Memeriksa checkpoint sebelum mencoba lagi...';
                    await delay(1000 * 2 ** failures);
                    state = await request('GET');
                }
            }
        } catch (error) {
            message.textContent = error.message + ' Data utama belum dinyatakan selesai; periksa checkpoint dengan tombol Lanjutkan.';
            resume.hidden = false;
        } finally { running = false; }
    }
    resume.addEventListener('click', run);
    run();
})();
</script>
@endpush
@endif
