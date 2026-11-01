@extends('layouts.app')
@section('title', 'Tambah BOM')
@section('content')
    <x-page-header
        title="Tambah master BOM"
        section="Master BOM"
        subtitle="Isi 16 kolom data FG dan material penyusunnya."
    />
    <form method="POST" action="{{ route('bom.preview') }}">
        @csrf
        @include('master.bom._form')
    </form>
@endsection
