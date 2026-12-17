
@extends('layouts.app')
@section('title', 'Tutup Bulan Calculation Material')
@section('content')
    @php
        $formatInteger = [\App\Services\ImportCalculationFormula::class, 'formatInteger'];
        $level = [\App\Services\ImportCalculationFormula::class, 'formatTwoDecimals'];
        $isClosed = $preview && $preview['closing'] !== null;
    @endphp

    <x-page-header section="Calculation Material" title="Tutup bulan" subtitle="Rekonsiliasi saldo akhir A3 untuk dasar perencanaan bulan berikutnya.">
        @can('a3.view')
            @if ($period)
                <a class="btn btn-outline-primary" href="{{ route('a3-report.index', ['date_from' => $period->month->format('Y-m-d'), 'date_to' => $period->month->copy()->endOfMonth()->format('Y-m-d'), 'source' => $source]) }}">Buka A3 bulan ini</a>
            @endif
        @endcan
        <a class="btn btn-light" href="{{ route('calculation-import.index', ['period' => $period?->id, 'source' => $source]) }}">Kembali ke Calculation Material</a>
    </x-page-header>

    <div class="card mb-3">
        <form method="GET" class="filter-bar border-0" action="{{ route('calculation-import.closing.index') }}">
            <div>
                <label class="form-label" for="closing-period">Bulan yang ditutup</label>
                <select class="form-select" id="closing-period" name="period" @disabled($periods->isEmpty())>
                    @foreach ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>
                            {{ $option->month->translatedFormat('F Y') }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="form-label" for="closing-source">SOURCE</label>
                <select class="form-select" id="closing-source" name="source">
                    @foreach (['IMPORT', 'LOCAL'] as $option)
                        <option value="{{ $option }}" @selected($source === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>

            <button class="btn btn-primary" type="submit" @disabled($periods->isEmpty())>
                Tampilkan preview
            </button>
        </form>
    </div>

    @if (! $preview)
        <x-alert type="info">
            Belum ada bulan forecast. Tambahkan bulan melalui SO terlebih dahulu.
        </x-alert>
    @else
        <div class="panel-note mb-3">
            <strong>{{ $period->month->translatedFormat('F Y') }} · {{ $source }} · {{ $isClosed ? 'Ditutup' : 'Terbuka' }}</strong>

            <div>
                Saldo acuan: On Hand A3 per
                {{ \Carbon\Carbon::parse($preview['asOf'])->translatedFormat('d F Y') }}.
                Semua material SOURCE ini diperiksa, tanpa mengikuti pencarian atau pagination Calculation Material.
            </div>

            <div>
                Selisih = On Hand A3 − estimasi stok akhir.
                Level aktual = On Hand A3 ÷ USE bulan berikutnya.
                Saldo kosong harus dilengkapi; saldo 0 tetap valid.
            </div>

            <div>
                Rencana pembelian hasil perhitungan ulang perlu dicocokkan dengan PO berjalan sebelum membuat PO baru.
            </div>
        </div>

        @foreach ($preview['errors'] as $message)
            <x-alert type="warning">{{ $message }}</x-alert>
        @endforeach

        <div class="card mb-3">
            <x-table>
                <thead>
                    <tr>
                        <th>PART NO ERP</th>
                        <th>UNIT</th>
                        <th class="numeric">Estimasi akhir</th>
                        <th class="numeric">On Hand akhir A3</th>
                        <th class="numeric">Selisih</th>
                        <th class="numeric">Target level</th>
                        <th class="numeric">Level proyeksi</th>
                        <th class="numeric">Level aktual</th>
                        <th>Pemeriksaan</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse ($preview['rows'] as $row)
                        <tr>
                            <td class="code">{{ $row['material']['part_no_erp'] }}</td>
                            <td>{{ $row['material']['unit'] ?? '—' }}</td>

                            {{-- Estimasi akhir: pembulatan bilangan bulat --}}
                            <td class="numeric">
                                {{ number_format(round($row['calculation']['stock_end']), 0, '.', ',') }}
                            </td>

                            <td class="numeric">
                                {{ $formatInteger($row['actual_stock']) }}
                            </td>

                            {{-- Selisih: pembulatan bilangan bulat --}}
                            <td class="numeric">
                                {{ number_format(round($row['variance']), 0, '.', ',') }}
                            </td>

                            <td class="numeric">
                                {{ $level($row['calculation']['target_level']) }}
                            </td>

                            <td class="numeric">
                                {{ $level($row['calculation']['stock_level']) }}
                            </td>

                            <td class="numeric">
                                {{ $level($row['calculation']['actual_stock_level']) }}
                            </td>

                            <td>
                                @if ($row['error'])
                                    <span class="text-danger">{{ $row['error'] }}</span>
                                @else
                                    {{ $isClosed ? 'Disahkan' : 'Saldo tersedia; perlu verifikasi fisik' }}

                                    @if ($row['calculation']['error'])
                                        <small class="d-block text-secondary">
                                            Proyeksi belum lengkap: {{ $row['calculation']['error'] }}
                                        </small>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9">Belum ada material.</td>
                        </tr>
                    @endforelse
                </tbody>
            </x-table>
        </div>

        @if ($isClosed || ! $preview['errors'])
            <form method="POST"
                action="{{ route($isClosed ? 'calculation-import.closing.reopen' : 'calculation-import.closing.close') }}"
                class="card mb-3">

                @csrf

                <input type="hidden" name="period" value="{{ $period->id }}">
                <input type="hidden" name="source" value="{{ $source }}">
                <input type="hidden" name="token" value="{{ $preview['token'] }}">

                <div class="card-body">
                    <label class="form-label" for="closing-reason">
                        {{ $isClosed ? 'Alasan membuka kembali bulan' : 'Catatan rekonsiliasi dan alasan selisih' }}
                    </label>

                    <textarea class="form-control" name="reason" id="closing-reason"
                        rows="3" maxlength="1000" required>{{ old('reason') }}</textarea>

                    <label class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="confirmed" value="1" required>

                        <span class="form-check-label">
                            {{ $isClosed
                                ? 'Saya memahami dasar stok aktual dari penutupan ini akan dilepas dan proyeksi berikutnya dihitung ulang.'
                                : 'Saya sudah memeriksa kelengkapan transaksi A3 dan kesesuaian saldo dengan stok fisik.' }}
                        </span>
                    </label>

                    <p class="form-text mb-0">
                        {{ $isClosed
                            ? 'Buka kembali dari bulan terbaru untuk SOURCE ini. Riwayat penutupan tetap tersimpan.'
                            : 'Preview berlaku 30 menit. Estimasi dan level bulan ini disimpan, On Hand akhir A3 menjadi stok awal bulan berikutnya. Target level tetap mengikuti pengaturan.' }}
                    </p>
                </div>

                <div class="card-footer">
                    <button class="btn {{ $isClosed ? 'btn-outline-danger' : 'btn-primary' }}" type="submit">
                        {{ $isClosed ? 'Buka kembali bulan' : 'Konfirmasi tutup bulan' }}
                    </button>
                </div>
            </form>
        @endif

        @if ($history->isNotEmpty())
            <div class="card">
                <div class="card-header">
                    Riwayat penutupan {{ $period->month->translatedFormat('F Y') }} · {{ $source }}
                </div>

                <div class="card-body">
                    @foreach ($history as $entry)
                        <details class="mb-3">
                            <summary>
                                {{ $entry->id }} ·
                                {{ $entry->closed_at->format('d-m-Y H:i') }} ·
                                {{ $entry->closedBy?->name ?? 'Pengguna dihapus' }} ·
                                {{ $entry->reopened_at ? 'Dibuka kembali' : 'Ditutup' }}
                            </summary>

                            <p class="mt-2 mb-1">
                                Catatan penutupan: {{ $entry->reason }}
                            </p>

                            @if ($entry->reopened_at)
                                <p>
                                    {{ $entry->reopened_at->format('d-m-Y H:i') }} ·
                                    {{ $entry->reopenedBy?->name ?? 'Pengguna dihapus' }} ·
                                    {{ $entry->reopen_reason }}
                                </p>
                            @endif

                            <x-table>
                                <thead>
                                    <tr>
                                        <th>PART NO ERP</th>
                                        <th>UNIT</th>
                                        <th class="numeric">Estimasi akhir</th>
                                        <th class="numeric">On Hand A3</th>
                                        <th class="numeric">Selisih</th>
                                        <th class="numeric">Level proyeksi</th>
                                        <th class="numeric">Level aktual</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    @foreach ($entry->lines as $line)
                                        <tr>
                                            <td>{{ $line->part_no_erp }}</td>
                                            <td>{{ $line->unit ?? '—' }}</td>

                                            {{-- Estimasi akhir riwayat: pembulatan bilangan bulat --}}
                                            <td class="numeric">
                                                {{ number_format(round($line->calculation_snapshot['stock_end']), 0, '.', ',') }}
                                            </td>

                                            <td class="numeric">
                                                {{ $formatInteger($line->actual_stock) }}
                                            </td>

                                            {{-- Selisih riwayat: pembulatan bilangan bulat --}}
                                            <td class="numeric">
                                                {{ number_format(round($line->variance), 0, '.', ',') }}
                                            </td>

                                            <td class="numeric">
                                                {{ $level($line->calculation_snapshot['stock_level']) }}
                                            </td>

                                            <td class="numeric">
                                                {{ $level($line->calculation_snapshot['actual_stock_level']) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </x-table>
                        </details>
                    @endforeach
                </div>
            </div>
        @endif
    @endif
@endsection
