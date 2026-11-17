@extends('layouts.app')
@section('title', 'Preview perubahan BOM')
@section('content')
    <x-page-header
        :title="$data ? 'Preview master BOM' : 'Preview nonaktifkan BOM'"
        section="Master BOM"
        subtitle="Berlaku untuk perhitungan aktif di seluruh periode"
    />
    <x-alert :type="$data ? 'info' : 'warning'">
        {{
            $data
                ? 'Periksa atribut sebelum menyimpan versi master baru.'
                : 'Relasi material ini akan dinonaktifkan di seluruh periode. Tinjau dampaknya terhadap kelengkapan BOM FG.'
        }}
    </x-alert>
    @if ($data)
        @if ($materialSizeWarnings ?? [])
            <x-alert type="warning">
                <ul class="mb-0">
                    @foreach ($materialSizeWarnings as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </x-alert>
        @endif
        @if (($materialSizeUpdates ?? []))
            <div class="card mb-4" data-bom-size-updates>
                <div class="card-header"><strong>Pengisian otomatis ukuran material</strong></div>
                <div class="card-body">
                    <p class="mb-2">{{ count(($materialSizeUpdates ?? [])) }} baris BOM aktif lainnya {{ 'akan' }} diisi karena seluruh PART NO OLD sama. Ukuran yang sudah terisi tetap dipertahankan dan setiap baris dapat diedit sendiri.</p>
                    <ul class="mb-0">
                        @foreach (collect(($materialSizeUpdates ?? []))->groupBy(fn ($update) => json_encode([$update['part_no_old'], $update['ukuran_material']])) as $group)
                            <li>
                                {{ $group->first()['part_no_old'] }}:
                                @integer($group->first()['ukuran_material'])
                                ({{ $group->count() }} baris)
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
        <div class="card mb-4">
            <x-table>
                <thead>
                    <tr>
                        <th>Atribut</th>
                        <th>Nilai lama</th>
                        <th>Nilai baru</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (\App\Services\ExcelHeaderMapper::bomInputFields() as $header => $field)
                        <tr>
                            <td>{{ $header }}</td>
                            @if ($field === 'price')
                                <td>{{ $old?->price === null ? '—' : 'Rp ' . \App\Models\BomMaster::formatPrice($old->price) }}</td>
                                <td>{{ ($fields['price'] ?? null) === null ? '—' : 'Rp ' . \App\Models\BomMaster::formatPrice($fields['price']) }}</td>
                            @elseif ($field === 'snp')
                                <td>@integer($old?->snp)</td>
                                <td>@integer($fields['snp'] ?? null)</td>
                            @elseif ($field === 'ukuran_material')
                                <td>@integer($old?->ukuran_material)</td>
                                <td>@integer($fields['ukuran_material'] ?? null)</td>
                            @elseif ($field === 'use')
                                <td>{{ \App\Models\BomMaster::formatUse($old?->use) ?? '—' }}</td>
                                <td>{{ \App\Models\BomMaster::formatUse($fields['use'] ?? null) ?? '—' }}</td>
                            @else
                                <td>{{ $old?->$field ?? '—' }}</td>
                                <td>{{ $fields[$field] ?? '—' }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        </div>
    @else
        <x-card class="mb-4" title="Relasi BOM terdampak">
            {{ $old->part_no_fg_erp }} → {{ $old->part_no_erp }} / {{ $old->source }}
        </x-card>
    @endif
    <form
        method="POST"
        action="{{ route('bom.commit') }}"
        data-confirm="Simpan perubahan master BOM untuk seluruh periode?"
    >
        @csrf
        <input type="hidden" name="token" value="{{ $token }}" />
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="confirmed" id="confirmed" value="1" required />
            <label class="form-check-label" for="confirmed">Saya telah meninjau perubahan BOM dan dampaknya.</label>
        </div>
        <button class="btn btn-primary" type="submit">Konfirmasi & simpan</button>
        <a class="btn btn-light" href="{{ route('bom.index') }}">Batal</a>
    </form>
@endsection
