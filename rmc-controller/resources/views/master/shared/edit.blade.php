@extends('layouts.app')
@section('title','Edit '.$meta['title'])
@section('content')
<x-page-header :title="'Edit '.$meta['title']" section="Master data" :subtitle="'Perbarui data '.$record->{$meta['code']}" />
<form method="POST" action="{{ route($routeKey.'.update',$record) }}">@csrf @method('PUT') @include('master.'.$meta['view'].'._form')</form>
@endsection

