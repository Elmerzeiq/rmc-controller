@extends('layouts.guest')
@section('content')
    <div class="login-shell">
        <section class="login-story">
            <div class="login-brand">
                <img
                    class="login-company-logo"
                    src="{{ asset('assets/pt-sanoh.png') }}"
                    alt="Logo PT Sanoh"
                    width="1720"
                    height="619"
                />
                <strong class="d-block mt-3">{{ config('app.name') }}</strong>
            </div>
            <div>
                <div class="login-tag mb-3">Sistem Informasi Purchasing</div>
                <h1>
                    Perencanaan tepat.
                    <br />
                    Produksi terkendali.
                </h1>
                <p class="mt-4 mb-0">Hubungkan sales order, bill of materials, dan kebutuhan material dalam satu ruang kerja.</p>
            </div>
            <div class="small opacity-50 mt-4">Manufacturing · Planning · Control</div>
        </section>
        <section class="login-form">
            @if (session('status'))<x-alert type="success">{{ session('status') }}</x-alert>@endif
            @if ($passwordHelp ?? false)
                <h2 class="h4 fw-bold mb-2">Lupa password</h2>
                <p class="text-secondary">Hubungi administrator untuk melakukan reset password. Sampaikan identitas akun Anda melalui jalur internal perusahaan.</p>
                <a href="{{ route('login') }}">Kembali ke login</a>
            @else
            <div class="eyebrow mb-2">Selamat datang kembali</div>
            <h2 class="h4 fw-bold mb-2">Masuk ke workspace</h2>
            <p class="text-secondary small mb-4">Gunakan akun internal yang terdaftar.</p>
            @if ($errors->any())
                <x-alert type="error">{{ $errors->first() }}</x-alert>
            @endif
            <form method="POST" action="{{ route('login.store') }}">
                @csrf
                <x-form.input name="email" type="email" label="Email" required autocomplete="username" autofocus />
                <x-form.input
                    name="password"
                    type="password"
                    label="Password"
                    required
                    autocomplete="current-password"
                />
                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" name="remember" value="1" id="remember" />
                    <label class="form-check-label small" for="remember">Ingat saya</label>
                </div>
                <button class="btn btn-primary w-100" type="submit">
                    Masuk ke {{ config('app.name') }}
                    <i class="bi bi-arrow-right ms-auto"></i>
                </button>
            </form>
            <a class="d-inline-block mt-3" href="{{ route('password.request') }}">Lupa password?</a>
            @endif
            <p class="text-secondary mt-4 mb-0" style="font-size: 0.69rem"><i class="bi bi-shield-check me-1"></i>
            Akses mengikuti role dan izin akun Anda.</p>
        </section>
    </div>
@endsection
