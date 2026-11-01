@extends('layouts.app')
@section('title', 'Tambah pengguna')
@section('content')
    <x-page-header
        title="Tambah pengguna"
        section="Administrasi"
        subtitle="Buat akun internal dan tetapkan role akses."
    />
    <form method="POST" action="{{ route('users.store') }}">
        @csrf
        @include('users._form')
    </form>
@endsection
