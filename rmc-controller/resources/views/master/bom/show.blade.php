@extends('layouts.app')
@section('title','Detail BOM #'.$bom->id)
@section('content')
<x-page-header :title="$bom->part_no_fg_erp.' → '.$bom->part_no_erp" section="Master BOM" :subtitle="'BOM #'.$bom->id.' / '.$bom->source">
<a class="btn btn-light" href="{{ route('bom.index') }}">Kembali</a>
@can('master.manage')@if($bom->is_current&&$bom->is_active)<a class="btn btn-primary" href="{{ route('bom.edit',$bom) }}">Edit BOM</a><form method="POST" action="{{ route('bom.deactivate-preview',$bom) }}">@csrf<button class="btn btn-light text-danger" type="submit">Preview nonaktifkan</button></form>@endif @endcan
</x-page-header>
<x-card title="Atribut sumber"><dl class="row mb-0">@foreach(\App\Services\ExcelHeaderMapper::BOM as $header=>$field)<dt class="col-6 text-secondary small mb-2">{{ $header }}</dt><dd class="col-6 small mb-2">{{ $bom->$field??'—' }}</dd>@endforeach</dl><div class="border-top mt-3 pt-3"><x-status-badge :status="$bom->is_current&&$bom->is_active?'active':'inactive'" /><a class="small ms-3" href="{{ route('imports.bom.show',$bom->batch) }}">Batch #{{ $bom->import_batch_id }}</a></div></x-card>
<div class="panel-note mt-4">Master aktif dipakai ulang oleh seluruh bulan dan siklus. Kebutuhan material = qty SO atau Forecast Marketing × USE. RASIO NG tidak diterapkan.</div>
@if($bom->periodValues->count())<div class="card mt-4"><div class="card-header">Arsip data bulanan sebelum BOM menjadi master tetap</div><x-table><thead><tr><th>Bulan</th><th>FORECAST FG sumber</th><th>Kebutuhan material sumber</th></tr></thead><tbody>@foreach($bom->periodValues->sortBy(fn($v)=>$v->period->month) as $v)<tr><td>{{ $v->period->month->format('M Y') }}</td><td class="numeric">@number($v->forecast_fg)</td><td class="numeric">@number($v->material_requirement)</td></tr>@endforeach</tbody></x-table></div>@endif
@endsection
