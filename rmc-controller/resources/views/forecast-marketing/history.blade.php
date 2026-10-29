@extends('layouts.app')
@section('title','Riwayat forecast')
@section('content')
<x-page-header title="Riwayat revisi forecast" section="Forecast marketing" subtitle="Nilai aktif dan versi terdahulu per FG serta bulan."><a class="btn btn-light" href="{{ route('forecast-marketing.index',['cycle'=>request('cycle')]) }}">Kembali</a></x-page-header>
<div class="card">@if($forecasts->count())<x-table><thead><tr><th>FG ERP</th><th>Bulan</th><th class="numeric">Kuantitas</th><th>Batch</th><th>Status</th><th>Pengguna</th><th>Waktu</th></tr></thead><tbody>@foreach($forecasts as $f)<tr><td class="code">{{ $f->partFg->part_no_fg_erp }}</td><td>{{ $f->period->month->format('M Y') }}</td><td class="numeric">@number($f->quantity)</td><td><a href="{{ route('imports.forecast.show',$f->batch) }}">#{{ $f->import_batch_id }}</a></td><td><x-status-badge :status="$f->superseded_at?'superseded':'active'" /></td><td>{{ $f->batch->user->name }}</td><td>{{ $f->created_at->format('d M Y H:i') }}</td></tr>@endforeach</tbody></x-table><x-pagination :records="$forecasts" />@else<x-empty-state title="Belum ada riwayat forecast" />@endif</div>
@endsection

