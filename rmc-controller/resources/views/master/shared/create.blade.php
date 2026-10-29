@extends('layouts.app')
@section('title','Tambah '.$meta['title'])
@section('content')
<x-page-header :title="'Tambah '.$meta['title']" section="Master data" subtitle="Lengkapi informasi referensi baru." />
<form method="POST" action="{{ route($routeKey.'.store') }}">@csrf @include('master.'.$meta['view'].'._form')</form>
@endsection

