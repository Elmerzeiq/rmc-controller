@extends('layouts.app')
@section('title', 'A3 Report')
@section('content')
    @php
        $format = [\App\Services\ImportCalculationFormula::class, 'format'];
        $formatInteger = static function (?string $value) use ($format): string {
            if ($value === null) {
                return $format(null);
            }

            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            if (($fraction[0] ?? '0') >= '5') {
                $whole = str_starts_with($whole, '-') ? bcsub($whole, '1', 0) : bcadd($whole, '1', 0);
            }
            if (bccomp($whole, '0', 0) === 0) {
                $whole = '0';
            }

            return $format($whole);
        };
        $controls = [
            ['type' => 'schedule_receipt', 'label' => 'Schedule Receipt'],
            ['type' => 'actual_receipt', 'label' => 'Actual Receipt'],
            ['type' => 'outstanding_receipt', 'label' => 'Outstanding Receipt'],
            ['type' => 'plan_use', 'label' => 'Plan Use'],
            ['type' => 'actual_out', 'label' => 'Actual Out'],
            ['type' => 'simulated_stock', 'label' => 'Simulated Stock'],
            ['type' => 'actual_stock', 'label' => 'Actual Stock'],
        ];
    @endphp
    <x-page-header section="Perencanaan material" title="A3 Report" subtitle="Kontrol harian material IMPORT berdasarkan BOM aktif dan Calculation Import.">
        @can('import.manage')
            @if ($data)
                <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#a3HolidayModal">
                    <i class="bi bi-calendar-plus" aria-hidden="true"></i>Tambah hari libur
                </button>
            @endif
        @endcan
    </x-page-header>
    <div class="card mb-4">
        <form method="GET" action="{{ route('a3-report.index') }}" class="filter-bar border-0">
            <div>
                <label class="form-label" for="period">Bulan laporan</label>
                <select class="form-select" name="period" id="period" @disabled($periods->isEmpty())>
                    @forelse ($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->id === $option->id)>
                            {{ $option->month->translatedFormat('F Y') }}
                        </option>
                    @empty
                        <option value="">Belum ada bulan forecast</option>
                    @endforelse
                </select>
            </div>
            <button class="btn btn-primary" type="submit" @disabled($periods->isEmpty())>
                <i class="bi bi-search" aria-hidden="true"></i>Tampilkan
            </button>
        </form>
    </div>
    @if (! $period)
        <x-alert type="info">Belum ada bulan forecast. Tambahkan atau impor data SO terlebih dahulu melalui Calculation Import.</x-alert>
    @else
        <div class="ci-overview mb-4">
            <div class="ci-overview-icon"><i class="bi bi-calendar3" aria-hidden="true"></i></div>
            <div>
                <div class="ci-eyebrow">A3 MATERIAL IMPORT</div>
                <strong>{{ $period->month->translatedFormat('F Y') }}</strong>
                <p>{{ $data['rows']->count() }} material · {{ count($data['dates']) }} hari kerja · Beginning Stock bulan berikutnya mengikuti Actual Stock akhir bulan ini.</p>
            </div>
            <span class="ci-source-badge">BOM IMPORT AKTIF</span>
        </div>
        <div class="d-flex flex-wrap gap-3 align-items-center mb-3 a3-legend">
            <span><i class="ci-dot ci-dot-low" aria-hidden="true"></i>Merah: stok ≤ MIN</span>
            <span><i class="ci-dot ci-dot-near" aria-hidden="true"></i>Kuning: stok ≤ MIN + 1 SNP</span>
            <span><i class="ci-dot ci-dot-ok" aria-hidden="true"></i>Hijau: stok aman</span>
            <span class="text-secondary">Plan Use dibagi rata pada hari kerja; sisa pembulatan dialokasikan ke hari kerja terakhir.</span>
        </div>
        @if ($data['holidays']->isNotEmpty())
            <div class="card mb-3">
                <div class="card-body py-2 d-flex flex-wrap gap-2 align-items-center">
                    <strong>Hari libur custom:</strong>
                    @foreach ($data['holidays'] as $holiday)
                        <span class="badge text-bg-light border">
                            {{ $holiday->date->format('d-m') }} · {{ $holiday->name }}
                            @can('import.manage')
                                <form method="POST" action="{{ route('a3-report.holidays.destroy', [$data['report'], $holiday]) }}" class="d-inline">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                                    <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                                    <button class="btn btn-link btn-sm p-0 ms-1 text-danger" aria-label="Hapus hari libur {{ $holiday->name }}">
                                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @endcan
                        </span>
                    @endforeach
                </div>
            </div>
        @endif
        <div class="card a3-report-card">
            <div class="card-header">
                <strong>{{ $data['rows']->count() }} material aktif</strong>
                <span class="text-secondary ms-2">Jadwal penerimaan saat ini diinput manual; sumber PO terjadwal belum tersedia di aplikasi.</span>
            </div>
            <div class="a3-table-scroll" tabindex="0" aria-label="Tabel horizontal A3 Report">
                <table class="table table-bordered table-sm align-middle mb-0 a3-table">
                    <thead>
                        <tr>
                            <th scope="col">NO</th>
                            <th scope="col">ADDRESS</th>
                            <th scope="col">PART ERP</th>
                            <th scope="col">PART NO</th>
                            <th scope="col">DESCRIPTION</th>
                            <th scope="col" class="numeric">SNP</th>
                            <th scope="col" class="numeric">MIN</th>
                            <th scope="col" class="numeric">MAX</th>
                            <th scope="col" class="numeric">BEGINNING</th>
                            <th scope="col">CONTROL</th>
                            <th scope="col" class="numeric">TOTAL</th>
                            @foreach ($data['dates'] as $date)
                                <th scope="col" class="text-center a3-day-heading" title="{{ $date->translatedFormat('l, d F Y') }}">
                                    {{ $date->format('d') }}<small>{{ $date->format('D') }}</small>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['rows'] as $index => $row)
                            @php
                                $line = $row['line'];
                                $partNumbers = $row['source']['metadata']['part_no_old'] ?? [];
                                $statusClass = match ($row['status']) {
                                    'low' => 'a3-stock-low',
                                    'near' => 'a3-stock-near',
                                    'ok' => 'a3-stock-ok',
                                    default => 'a3-stock-empty',
                                };
                            @endphp
                            @foreach ($controls as $controlIndex => $control)
                                @php
                                    $type = $control['type'];
                                @endphp
                                <tr @class(['a3-material-start' => $controlIndex === 0])>
                                    @if ($controlIndex === 0)
                                        <td rowspan="7" class="text-center">{{ $index + 1 }}</td>
                                        <td rowspan="7" class="a3-static-cell">
                                            {{ $line->address ?: '—' }}
                                        </td>
                                        <td rowspan="7" class="code fw-semibold a3-static-cell">{{ $line->part_no_erp }}</td>
                                        <td rowspan="7" class="code a3-static-cell">{{ $partNumbers ? implode(' / ', $partNumbers) : '—' }}</td>
                                        <td rowspan="7" class="wrap a3-static-cell">
                                            {{ $line->part_name ?: '—' }}
                                            <small class="d-block text-secondary">{{ $line->unit ?: 'Tanpa UNIT' }}</small>
                                            <small class="d-block text-secondary">Plan production: {{ $line->plan_production }} · Forecast usage: {{ $format($line->forecast_usage) }}</small>
                                        </td>
                                        <td rowspan="7" class="numeric a3-static-cell">{{ $format($line->snp) }}</td>
                                        <td rowspan="7" class="numeric a3-static-cell">{{ $format($line->minimum_stock) }}</td>
                                        <td rowspan="7" class="numeric a3-static-cell">{{ $format($line->maximum_stock) }}</td>
                                        <td rowspan="7" class="numeric a3-static-cell">{{ $format($line->beginning_stock) }}</td>
                                        <td rowspan="7" class="a3-static-cell">
                                            <span class="a3-stock-indicator {{ $statusClass }}">{{ $row['status'] === 'empty' ? 'Belum diatur' : ucfirst($row['status']) }}</span>
                                            @can('import.manage')
                                                <button type="button" class="btn btn-sm btn-outline-secondary mt-2"
                                                    data-bs-toggle="modal" data-bs-target="#a3MaterialModal"
                                                    data-line-id="{{ $line->id }}" data-address="{{ $line->address }}"
                                                    data-minimum="{{ $line->minimum_stock }}" data-maximum="{{ $line->maximum_stock }}"
                                                    data-beginning="{{ $line->beginning_stock }}"
                                                    data-can-set-beginning="{{ $row['can_set_beginning'] ? '1' : '0' }}">
                                                    <i class="bi bi-pencil" aria-hidden="true"></i>Atur
                                                </button>
                                            @endcan
                                        </td>
                                    @endif
                                    <th scope="row" class="a3-control-label">{{ $control['label'] }}</th>
                                    <td class="numeric fw-semibold">{{ in_array($type, ['plan_use', 'simulated_stock'], true) ? $formatInteger($row['totals'][$type]) : $format($row['totals'][$type]) }}</td>
                                    @foreach ($data['dates'] as $date)
                                        @php
                                            $dateKey = $date->format('Y-m-d');
                                            $day = $row['daily'][$dateKey];
                                            $entry = $day['entries'][$type] ?? null;
                                            $value = $day[$type] ?? null;
                                            $isEditable = in_array($type, ['schedule_receipt', 'actual_receipt', 'actual_out'], true);
                                            $dailyStockClass = '';
                                            if ($type === 'actual_stock' && $day['actual_stock'] !== null && $line->minimum_stock !== null) {
                                                $stockBuffer = $line->snp !== null && bccomp($line->snp, '0', 6) > 0
                                                    ? $line->snp
                                                    : '0';
                                                $dailyStockClass = bccomp($day['actual_stock'], $line->minimum_stock, 6) <= 0
                                                    ? 'a3-stock-low'
                                                    : (bccomp($day['actual_stock'], bcadd($line->minimum_stock, $stockBuffer, 6), 6) <= 0
                                                        ? 'a3-stock-near'
                                                        : '');
                                            }
                                        @endphp
                                        <td class="numeric a3-day-cell {{ $dailyStockClass }}">
                                            @if ($isEditable)
                                                @can('import.manage')
                                                    <button type="button" class="a3-value-button" data-bs-toggle="modal" data-bs-target="#a3DailyModal"
                                                        data-line-id="{{ $line->id }}" data-date="{{ $dateKey }}" data-type="{{ $type }}"
                                                        data-label="{{ $control['label'] }}" data-quantity="{{ $entry?->quantity ?? '0' }}"
                                                        data-reference="{{ $entry?->reference }}" data-notes="{{ $entry?->notes }}">
                                                        {{ $format($value) }}
                                                    </button>
                                                @else
                                                    {{ $format($value) }}
                                                @endcan
                                            @else
                                                {{ in_array($type, ['plan_use', 'simulated_stock'], true) ? $formatInteger($value) : $format($value) }}
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="{{ 11 + count($data['dates']) }}" class="p-0">
                                    <x-empty-state icon="box-seam" title="Belum ada material IMPORT aktif" message="Aktifkan material SOURCE IMPORT pada BOM untuk menampilkan A3 Report." />
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @can('import.manage')
            <div class="modal fade" id="a3DailyModal" tabindex="-1" aria-labelledby="a3DailyTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.daily-values', $data['report']) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <input type="hidden" name="line_id" />
                        <input type="hidden" name="date" />
                        <input type="hidden" name="type" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3DailyTitle">Input transaksi harian</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-secondary" data-a3-daily-context></p>
                            <x-form.input name="quantity" label="Jumlah" inputmode="decimal" maxlength="21" required />
                            <x-form.input name="reference" label="Referensi" maxlength="100" />
                            <label class="form-label mt-3" for="a3-notes">Keterangan</label>
                            <textarea class="form-control" name="notes" id="a3-notes" rows="2" maxlength="2000"></textarea>
                            <div class="form-text">Jumlah nol dapat digunakan untuk mengosongkan nilai harian. Actual Receipt/Out divalidasi agar stok aktual tidak negatif.</div>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan</button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="modal fade" id="a3MaterialModal" tabindex="-1" aria-labelledby="a3MaterialTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.material-settings', $data['report']) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <input type="hidden" name="line_id" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3MaterialTitle">Pengaturan material A3</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <x-form.input name="address" label="Address" maxlength="100" />
                            <x-form.input name="minimum_stock" label="Minimum stock (MIN)" inputmode="decimal" maxlength="21" />
                            <x-form.input name="maximum_stock" label="Maximum stock (MAX)" inputmode="decimal" maxlength="21" />
                            <div class="mt-3" data-a3-beginning-group>
                                <x-form.input name="beginning_stock" label="Beginning stock" inputmode="decimal" maxlength="21"
                                    help="Diisi manual hanya jika belum tersedia Actual Stock dari laporan bulan sebelumnya." />
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan pengaturan</button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="modal fade" id="a3HolidayModal" tabindex="-1" aria-labelledby="a3HolidayTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="POST" action="{{ route('a3-report.holidays.store', $data['report']) }}">
                        @csrf
                        <input type="hidden" name="revision" value="{{ $data['revision'] }}" />
                        <input type="hidden" name="planning_revision" value="{{ $data['planning_revision'] }}" />
                        <div class="modal-header">
                            <h2 class="modal-title fs-6" id="a3HolidayTitle">Tambah hari libur custom</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <x-form.input name="date" type="date" label="Tanggal" :min="$period->month->startOfMonth()->format('Y-m-d')" :max="$period->month->endOfMonth()->format('Y-m-d')" required />
                            <x-form.input name="name" label="Nama hari libur" maxlength="100" required />
                        </div>
                        <div class="modal-footer">
                            <button class="btn btn-light" type="button" data-bs-dismiss="modal">Batal</button>
                            <button class="btn btn-primary" type="submit">Simpan hari libur</button>
                        </div>
                    </form>
                </div>
            </div>
            <script>
                document.addEventListener('DOMContentLoaded', () => {
                    const parseQuantity = (value) => {
                        const cleaned = value.replace(/[^\d.,]/g, '');
                        const decimalIndex = cleaned.lastIndexOf(',');
                        const integer = (decimalIndex === -1 ? cleaned : cleaned.slice(0, decimalIndex))
                            .replace(/\D/g, '')
                            .replace(/^0+(?=\d)/, '')
                            .slice(0, 14);
                        const fraction = decimalIndex === -1
                            ? ''
                            : cleaned.slice(decimalIndex + 1).replace(/\D/g, '').slice(0, 2);

                        return { integer: integer || '0', fraction, hasDecimal: decimalIndex !== -1 };
                    };
                    const formatQuantity = (value) => {
                        const { integer, fraction, hasDecimal } = parseQuantity(value);
                        const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

                        return grouped + (hasDecimal ? `,${fraction}` : '');
                    };
                    document.getElementById('a3DailyModal')?.addEventListener('show.bs.modal', (event) => {
                        const button = event.relatedTarget;
                        const form = event.target.querySelector('form');
                        form.elements.line_id.value = button.dataset.lineId;
                        form.elements.date.value = button.dataset.date;
                        form.elements.type.value = button.dataset.type;
                        const quantity = form.elements.quantity;
                        const originalQuantity = button.dataset.quantity ?? '0';
                        const [integer, fraction = ''] = originalQuantity.split('.');
                        const displayFraction = fraction.slice(0, 2).replace(/0+$/, '');
                        quantity.value = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.')
                            + (displayFraction ? `,${displayFraction}` : '');
                        quantity.dataset.original = originalQuantity;
                        quantity.dataset.initialDisplay = quantity.value;
                        quantity.dataset.edited = '0';
                        form.elements.reference.value = button.dataset.reference ?? '';
                        form.elements.notes.value = button.dataset.notes ?? '';
                        event.target.querySelector('[data-a3-daily-context]').textContent =
                            `${button.dataset.label} · ${button.dataset.date}`;
                    });
                    const quantity = document.querySelector('#a3DailyModal [name="quantity"]');
                    quantity?.addEventListener('keydown', (event) => {
                        if (event.key !== '.') {
                            return;
                        }
                        event.preventDefault();
                        quantity.setRangeText(',', quantity.selectionStart, quantity.selectionEnd, 'end');
                        quantity.dispatchEvent(new Event('input', { bubbles: true }));
                    });
                    quantity?.addEventListener('paste', (event) => {
                        event.preventDefault();
                        const pasted = event.clipboardData.getData('text').trim();
                        let normalized = pasted;
                        if (pasted.includes(',')) {
                            normalized = pasted.replace(/\./g, '');
                        } else if (/\.\d{1,2}$/.test(pasted)) {
                            const decimalIndex = pasted.lastIndexOf('.');
                            normalized = pasted.slice(0, decimalIndex).replace(/\./g, '')
                                + ',' + pasted.slice(decimalIndex + 1);
                        }
                        quantity.setRangeText(normalized, quantity.selectionStart, quantity.selectionEnd, 'end');
                        quantity.dispatchEvent(new Event('input', { bubbles: true }));
                    });
                    quantity?.addEventListener('input', () => {
                        quantity.dataset.edited = '1';
                        const caret = quantity.selectionStart ?? quantity.value.length;
                        const digitsBeforeCaret = quantity.value.slice(0, caret).replace(/\D/g, '').length;
                        const decimalBeforeCaret = quantity.value.slice(0, caret).includes(',');
                        quantity.value = formatQuantity(quantity.value);

                        let nextCaret = 0;
                        let digitsSeen = 0;
                        while (nextCaret < quantity.value.length && digitsSeen < digitsBeforeCaret) {
                            if (/\d/.test(quantity.value[nextCaret])) {
                                digitsSeen++;
                            }
                            nextCaret++;
                        }
                        if (decimalBeforeCaret && quantity.value[nextCaret] === ',') {
                            nextCaret++;
                        }
                        quantity.setSelectionRange(nextCaret, nextCaret);
                    });
                    quantity?.form.addEventListener('submit', () => {
                        if (quantity.dataset.edited !== '1') {
                            quantity.value = quantity.dataset.original;
                            return;
                        }
                        const { integer, fraction } = parseQuantity(quantity.value);
                        quantity.value = integer + (fraction ? `.${fraction}` : '');
                    });
                    document.getElementById('a3MaterialModal')?.addEventListener('show.bs.modal', (event) => {
                        const button = event.relatedTarget;
                        const form = event.target.querySelector('form');
                        form.elements.line_id.value = button.dataset.lineId;
                        form.elements.address.value = button.dataset.address ?? '';
                        form.elements.minimum_stock.value = button.dataset.minimum ?? '';
                        form.elements.maximum_stock.value = button.dataset.maximum ?? '';
                        const beginning = form.elements.beginning_stock;
                        const canSetBeginning = button.dataset.canSetBeginning === '1';
                        beginning.disabled = !canSetBeginning;
                        beginning.value = canSetBeginning ? (button.dataset.beginning ?? '') : '';
                        event.target.querySelector('[data-a3-beginning-group]').classList.toggle('d-none', !canSetBeginning);
                    });
                });
            </script>
        @endcan
    @endif
@endsection
