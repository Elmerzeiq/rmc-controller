@props(['status'])
@php
    $map = [
        'committed' => ['teal', 'Committed'],
        'preview' => ['blue', 'Siap ditinjau'],
        'chunk_reading' => ['blue', 'Membaca Excel'],
        'chunk_validating' => ['blue', 'Memvalidasi import'],
        'chunk_commit' => ['blue', 'Menyiapkan penyimpanan'],
        'queued' => ['amber', 'Menunggu preview'],
        'processing' => ['blue', 'Menyiapkan preview'],
        'commit_queued' => ['amber', 'Menunggu penyimpanan'],
        'committing' => ['blue', 'Menyimpan data'],
        'valid' => ['teal', 'Valid'],
        'OK' => ['teal', 'OK'],
        'CEK' => ['amber', 'CEK'],
        'invalid' => ['red', 'Bermasalah'],
        'failed' => ['red', 'Gagal'],
        'superseded' => ['gray', 'Versi terdahulu'],
        'partially_superseded' => ['amber', 'Sebagian direvisi'],
        'LOCAL' => ['teal', 'LOCAL'],
        'IMPORT' => ['blue', 'IMPORT'],
        'MANUAL' => ['amber', 'MANUAL'],
        'AUTO' => ['blue', 'AUTO'],
        'active' => ['teal', 'Aktif'],
        'inactive' => ['gray', 'Nonaktif'],
        'error' => ['red', 'Error'],
        'warning' => ['amber', 'Peringatan'],
    ];
    [$color, $text] = $map[$status] ?? ['gray', $status ?? '—'];
@endphp
<span class="badge badge-soft-{{ $color }}">{{ $text }}</span>
