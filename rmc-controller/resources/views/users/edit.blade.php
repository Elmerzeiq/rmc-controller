@extends('layouts.app')
@section('title', 'Edit pengguna')
@section('content')
    <x-page-header
        :title="'Edit · ' . $user->name"
        section="Administrasi"
        subtitle="Perbarui akun, password, status, atau role."
    />
    <form method="POST" action="{{ route('users.update', $user) }}">
        @csrf
        @method('PUT')
        @include('users._form')
    </form>
@endsection
