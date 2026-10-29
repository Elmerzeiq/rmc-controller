@extends('layouts.app')
@section('title','Tambah BOM')
@section('content')
<x-page-header title="Tambah baris BOM" section="Master BOM" subtitle="Pilih planning cycle, FG, material, dan kuantitas per bulan." />
<div class="card mb-4"><div class="card-body"><label class="form-label" for="bom_cycle">Planning cycle</label><select class="form-select" id="bom_cycle" data-cycle-reload>@foreach($cycles as $c)<option value="{{ $c->id }}" @selected($cycle?->id===$c->id)>{{ $c->name }}</option>@endforeach</select></div></div>
<form method="POST" action="{{ route('bom.preview') }}">@csrf @include('master.bom._form')</form>
@endsection

