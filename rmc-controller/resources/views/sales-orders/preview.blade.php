@extends('layouts.app')
@section('title', 'Preview SO')
@section('content')
    <x-page-header
        :title="$old ? 'Preview edit SO' : 'Preview input SO'"
        section="Data SO"
        :subtitle="$planning->name"
    />
    <x-alert type="info">
        Periksa identitas dan qty sebelum menyimpan. Kebutuhan material pada BOM Conversion akan mengikuti SO ini.
    </x-alert>
    <x-card title="Identitas sales order" class="mb-4">
        <dl class="row mb-0">
            @foreach (\App\Services\ExcelHeaderMapper::SO as $label => $field)
                <dt class="col-sm-4 mb-2">{{ $label }}</dt>
                <dd class="col-sm-8 mb-2">{{ $fields[$field] ?? '—' }}</dd>
            @endforeach
        </dl>
    </x-card>
    <div class="card mb-4">
        <div class="card-header">Qty per bulan forecast</div>
        <x-table>
            <thead>
                <tr><th>Bulan</th><th class="numeric">Qty SO</th></tr>
            </thead>
            <tbody>
                @foreach ($periods as $period)
                    <tr>
                        <td>{{ $period->month->translatedFormat('F Y') }}</td>
                        <td class="numeric">{{ isset($quantities[$period->month->format('Y-m-d')]) ? rtrim(rtrim($quantities[$period->month->format('Y-m-d')], '0'), '.') : 'Dilewati' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    </div>
    <form method="POST" action="{{ route('sales-orders.commit') }}" data-confirm="Simpan SO pada rencana aktif?">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}" />
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="confirmed" id="confirmed" value="1" required />
            <label class="form-check-label" for="confirmed">Saya sudah meninjau identitas dan qty SO.</label>
        </div>
        <button class="btn btn-primary" type="submit">Konfirmasi & simpan</button>
        <button class="btn btn-light" type="button" onclick="window.history.back()">Kembali ke form</button>
        <a class="btn btn-light" href="{{ route('sales-orders.index', []) }}">Batal</a>
    </form>
@endsection
