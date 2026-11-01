@extends('layouts.app')
@section('title', 'Edit BOM')
@section('content')
    <x-page-header
        :title="'Revisi BOM · ' . $bom->part_no_fg_erp"
        section="Master BOM"
        :subtitle="$bom->part_no_erp . ' / ' . $bom->source"
    />
    <form method="POST" action="{{ route('bom.preview') }}">
        @csrf
        @include('master.bom._form')
    </form>
@endsection
