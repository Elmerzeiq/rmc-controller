@extends('layouts.app')
@section('title', 'Calculation Local')
@section('content')
    <x-page-header section="Material planning" title="Calculation Local" subtitle="Perencanaan pembelian bulanan untuk material SOURCE LOCAL.">
        @if ($period)
            <a class="btn btn-outline-primary" href="{{ route('calculation-local.index', [...request()->except('page', 'export'), 'cycle' => $cycle->id, 'period' => $period->id, 'export' => 1]) }}">
                <i class="bi bi-download me-2"></i>Export Excel
            </a>
        @endif
    </x-page-header>
    <div class="card mb-4">
    <form method="GET" class="filter-bar border-0" action="{{ route('calculation-local.index') }}">
        <div class="filter-item">
            <label class="form-label" for="cycle">Planning cycle</label>
            <select class="form-select" id="cycle" name="cycle" data-cycle-reload>
                @foreach ($cycles as $option)
                    <option value="{{ $option->id }}" @selected($cycle?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="filter-item">
            <label class="form-label" for="period">Bulan perhitungan</label>
            <select class="form-select" id="period" name="period">
                @foreach ($periods as $option)
                    <option value="{{ $option->id }}" @selected($period?->id === $option->id)>{{ $option->month->translatedFormat('F Y') }}</option>
                @endforeach
            </select>
        </div>
        <div class="filter-grow">
            <label class="form-label" for="q">PART NO ERP</label>
            <input class="form-control" id="q" name="q" value="{{ request('q') }}" maxlength="255" placeholder="Cari kode material" />
        </div>
        <button class="btn btn-primary" type="submit">Tampilkan</button>
    </form>
    </div>
    @if (! $period)
        <x-empty-state icon="calculator" title="Belum ada bulan perhitungan" message="Siapkan planning cycle dan data SO terlebih dahulu." />
    @else
        <div class="panel-note mb-3">
            <strong>Draft · {{ $period->month->translatedFormat('F Y') }} · SOURCE LOCAL</strong>
            <div>Kebutuhan mengikuti SO dan BOM aktif. Masukkan stok awal bulan (akhir bulan sebelumnya). Satu baris per material dan UNIT; supplier berbeda tidak menggandakan stok.</div>
            <div>Kolom kosong berarti belum diisi atau data belum tersedia. Isi 0 jika memang tidak ada stok atau PO. Semua qty menggunakan UNIT pada baris tersebut.</div>
        </div>
        <div class="card mb-3">
            <div class="card-body">
                @can('import.manage')
                    @if ($cycle->is_active)
                        <form method="POST" action="{{ route('calculation-local.store') }}" class="row g-3 align-items-end">
                            @csrf
                            <input type="hidden" name="kind" value="days" />
                            <input type="hidden" name="cycle" value="{{ $cycle->id }}" />
                            <input type="hidden" name="period" value="{{ $period->id }}" />
                            <input type="hidden" name="revision" value="{{ $plan?->revision ?? 0 }}" />
                            <input type="hidden" name="cycle_revision" value="{{ $cycle->revision }}" />
                            <div class="col-sm-4 col-lg-3">
                                <label class="form-label" for="working_days">Hari kerja bulan ini</label>
                                <input class="form-control" type="number" id="working_days" name="working_days" min="1" max="31" required value="{{ old('working_days', $plan?->working_days) }}" />
                            </div>
                            <div class="col-sm-auto"><button class="btn btn-primary" type="submit">Simpan hari kerja</button></div>
                            <div class="col-lg text-secondary small">Berlaku untuk seluruh material pada bulan ini. USE/DAY dan level stok dihitung setelah hari kerja diisi.</div>
                        </form>
                    @else
                        <span>Siklus nonaktif hanya dapat dilihat. Hari kerja: {{ $plan?->working_days ?? '—' }}.</span>
                    @endif
                @else
                    <span>Hari kerja bulan ini: {{ $plan?->working_days ?? 'Belum diisi' }}.</span>
                @endcan
            </div>
        </div>
        @if ($coverage['unmatched']->isNotEmpty())
            <x-alert type="warning">
                {{ $coverage['unmatched']->count() }} ERP FG SO belum memiliki BOM aktif yang cocok:
                {{ $coverage['unmatched']->take(10)->join(', ') }}.
                Kebutuhan material FG tersebut belum dapat dihitung.
            </x-alert>
        @endif
        @if ($coverage['missing_period_ids'])
            <x-alert type="info">SO belum tersedia untuk bulan terpilih. Forecast berikutnya tetap ditampilkan jika tersedia.</x-alert>
        @endif
        <div class="card">
            <div class="card-header d-flex justify-content-between flex-wrap gap-2">
                <span>{{ $rows->total() }} kelompok material LOCAL</span>
                <span class="text-secondary small">Stok dan PO disimpan per siklus, bulan, material, dan UNIT</span>
            </div>
            @if ($rows->count())
                <x-table data-calculation-local-table>
                    <thead>
                        <tr>
                            <th>SUPPLIER</th>
                            <th>D.I.V</th>
                            <th>STATUS</th>
                            <th>CATEGORY</th>
                            <th>PART NO ERP</th>
                            <th>PART NO OLD</th>
                            <th>PART NAME</th>
                            <th>UNIT</th>
                            <th class="numeric">SNP</th>
                            <th class="numeric">PO BEFORE</th>
                            <th class="numeric">SO/PLAN {{ $period->month->format('M-Y') }}</th>
                            <th class="numeric">Persentase</th>
                            <th class="numeric">STOCK WH1</th>
                            <th class="numeric">STOCK WH2</th>
                            <th class="numeric">Total stok</th>
                            <th class="numeric">Kekurangan sebelum PO</th>
                            <th class="numeric">PO {{ $period->month->format('M-Y') }}</th>
                            <th class="numeric">ADD</th>
                            <th class="numeric">Total PO</th>
                            <th class="numeric">Estimasi stock end</th>
                            <th class="numeric">FC+1 {{ $period->month->copy()->addMonth()->format('M-Y') }}</th>
                            <th class="numeric">FC+2 {{ $period->month->copy()->addMonths(2)->format('M-Y') }}</th>
                            <th class="numeric">USE/DAY</th>
                            <th class="numeric">Level stok (hari)</th>
                            <th class="numeric">Saran PO (SNP)</th>
                            <th>Input</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>
                                    {{ $row['supplier'] ?? (count($row['metadata']['supplier_raw']) > 1 ? 'Pilih supplier' : '—') }}
                                    @if (! $row['supplier_valid'])<span class="d-block text-danger small">Supplier berubah di BOM</span>@endif
                                </td>
                                @foreach (['div', 'status', 'category'] as $field)
                                    <td>{{ implode(' / ', $row['metadata'][$field]) ?: '—' }}</td>
                                @endforeach
                                <td class="code fw-semibold">
                                    <a href="{{ route('material-accumulation.index', ['cycle' => $cycle->id, 'period' => $period->id, 'source' => 'LOCAL', 'q' => $row['part_no_erp']]) }}">{{ $row['part_no_erp'] }}</a>
                                </td>
                                <td>{{ implode(' / ', $row['metadata']['part_no_old']) ?: '—' }}</td>
                                <td>{{ $row['input']?->part_name ?? '—' }}</td>
                                <td>{{ $row['unit'] ?? '—' }}</td>
                                <td class="numeric">
                                    @if (count($row['metadata']['snp']) === 1)
                                        @integer($row['metadata']['snp'][0])
                                    @else
                                        {{ count($row['metadata']['snp']) > 1 ? 'Beragam' : '—' }}
                                    @endif
                                </td>
                                <td class="numeric">
                                    @number($row['po_before'])
                                    @if ($row['po_before_auto'])
                                        <small class="d-block text-secondary">Otomatis {{ $row['po_before_month'] }}</small>
                                    @endif
                                </td>
                                <td class="numeric fw-bold">@number($row['demand'])</td>
                                <td class="numeric">@number($row['percentage']){{ $row['percentage'] === null ? '' : '%' }}</td>
                                <td class="numeric">@number($row['input']?->stock_wh1)</td>
                                <td class="numeric">@number($row['input']?->stock_wh2)</td>
                                @foreach (['stock_total', 'balance'] as $field)
                                    <td class="numeric">@number($row[$field])</td>
                                @endforeach
                                <td class="numeric">@number($row['input']?->po_quantity)</td>
                                <td class="numeric">@number($row['input']?->additional_po)</td>
                                <td class="numeric">@number($row['total_po'])</td>
                                <td class="numeric fw-bold {{ $row['estimated_stock_end'] !== null && bccomp($row['estimated_stock_end'], '0', 6) < 0 ? 'text-danger' : '' }}">@number($row['estimated_stock_end'])</td>
                                @foreach (['fc1', 'fc2', 'use_per_day', 'stock_level', 'recommended_po'] as $field)
                                    <td class="numeric">@number($row[$field])</td>
                                @endforeach
                                <td>
                                    @can('import.manage')
                                        @if ($cycle->is_active)
                                            <a class="btn btn-sm btn-outline-primary" href="{{ route('calculation-local.edit', ['key' => $row['material_key'], 'cycle' => $cycle->id, 'period' => $period->id]) }}">Input / ubah</a>
                                        @endif
                                    @endcan
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-table>
                <x-pagination :records="$rows" />
            @else
                <x-empty-state icon="calculator" title="Belum ada material LOCAL untuk pilihan ini" message="Pastikan SO sudah dikonfirmasi dan cocok dengan BOM aktif SOURCE LOCAL." />
            @endif
        </div>
        <details class="panel-note mt-3">
            <summary>Dasar perhitungan</summary>
            <ul class="mb-0 mt-2">
                <li>Persentase = (SO/PLAN − PO BEFORE) ÷ PO BEFORE × 100%. PO BEFORE otomatis dari total PO bulan sebelumnya (PO utama + ADD) pada siklus, material, dan UNIT yang sama. Input awal manual tersedia jika total bulan sebelumnya belum lengkap.</li>
                <li>Kekurangan sebelum PO = SO/PLAN − (WH1 + WH2). Nilai negatif berarti stok melebihi kebutuhan.</li>
                <li>Total PO = PO utama + ADD. Estimasi stock end = WH1 + WH2 + Total PO − SO/PLAN.</li>
                <li>USE/DAY = SO/PLAN ÷ hari kerja. Level stok = estimasi stock end ÷ kebutuhan harian, memakai presisi sebelum pembulatan.</li>
                <li>Saran PO = kekurangan positif dibulatkan ke atas sesuai SNP. Jika SNP beragam atau kosong, tampilkan kekurangan positif tanpa pembulatan.</li>
                <li>FC+1 dan FC+2 adalah bulan kalender berikutnya pada siklus yang sama. Data yang belum tersedia tetap kosong.</li>
                <li>Draft mengikuti perubahan SO/BOM. Halaman ini belum memiliki proses persetujuan atau penerbitan PO.</li>
            </ul>
        </details>
    @endif
@endsection
