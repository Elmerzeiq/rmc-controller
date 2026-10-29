@extends('layouts.app')
@section('title','Input forecast marketing')
@section('content')
<x-page-header title="Input / revisi forecast" section="Forecast marketing" subtitle="Perubahan membuat versi baru; nilai terdahulu tetap tersimpan." />
<div class="card mb-4"><div class="card-body"><label class="form-label" for="forecast_cycle">Planning cycle</label><select class="form-select" id="forecast_cycle" data-cycle-reload>@foreach($cycles as $c)<option value="{{ $c->id }}" @selected($cycle?->id===$c->id)>{{ $c->name }}</option>@endforeach</select></div></div>
@if($cycle)<form method="POST" action="{{ route('forecast-marketing.preview') }}">@csrf<input type="hidden" name="planning_cycle_id" value="{{ $cycle->id }}"><div class="row"><div class="col-lg-7"><x-card title="Kuantitas finished goods"><x-form.select name="part_fg_id" label="PART NO FG ERP" :options="$fgs->pluck('part_no_fg_erp','id')->all()" :value="request('part_fg_id')" required /><x-form.select name="planning_period_id" label="Bulan" :options="$periods->mapWithKeys(fn($p)=>[$p->id=>$p->month->format('M Y')])->all()" :value="request('planning_period_id')" required /><x-form.input name="quantity" label="Kuantitas forecast FG baru" type="number" min="0" step="0.000001" max="999999999999" required /><button class="btn btn-primary" type="submit">Preview perubahan</button><a class="btn btn-light" href="{{ route('forecast-marketing.index',['cycle'=>$cycle->id]) }}">Batal</a></x-card></div></div></form>@else<x-empty-state title="Belum ada siklus aktif" />@endif
@endsection

