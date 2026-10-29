@extends('layouts.app')
@section('title','Preview forecast marketing')
@section('content')
<x-page-header title="Preview perubahan forecast" section="Forecast marketing" :subtitle="$cycle->name.' / '.$period->month->format('M Y').' / '.$fg->part_no_fg_erp" />
<div class="card mb-4"><x-table><thead><tr><th>FG ERP</th><th>Bulan</th><th class="numeric">Nilai lama</th><th class="numeric">Nilai baru</th><th class="numeric">Selisih</th></tr></thead><tbody><tr><td class="code">{{ $fg->part_no_fg_erp }}</td><td>{{ $period->month->format('M Y') }}</td><td class="numeric">@number($old?->quantity)</td><td class="numeric">@number($data['quantity'])</td><td class="numeric">@number($old?bcsub($data['quantity'],$old->quantity,6):null)</td></tr></tbody></x-table></div>
<div class="panel-note mb-4">Kebutuhan pada basis MARKETING dihitung ulang sebagai forecast baru × USE BOM. Input PO/ADD tetap disimpan, dan PO BEFORE mengikuti TOTAL bulan sebelumnya.</div>
<form method="POST" action="{{ route('forecast-marketing.commit') }}" data-confirm="Simpan versi baru forecast untuk FG dan bulan ini?">@csrf<input type="hidden" name="token" value="{{ $token }}"><div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirmed" id="confirmed" value="1" required><label class="form-check-label small" for="confirmed">Saya telah meninjau nilai lama dan baru.</label></div><button class="btn btn-primary" type="submit">Konfirmasi & simpan</button><a class="btn btn-light" href="{{ route('forecast-marketing.index',['cycle'=>$cycle->id]) }}">Batal</a></form>
@endsection

