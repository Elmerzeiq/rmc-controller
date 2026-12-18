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
            @if ($passwordOtp ?? false)
                <h2 class="h4 fw-bold mb-2">{{ $otpAuthenticated ? 'Ganti password' : 'Lupa password' }}</h2>
                <p class="text-secondary small">{{ ['email' => 'Langkah 1 dari 3: kirim kode ke email akun.', 'verify' => 'Langkah 2 dari 3: verifikasi kode OTP.', 'password' => 'Langkah 3 dari 3: tetapkan password baru.'][$otpStep] }}</p>
                @if ($errors->any())<x-alert type="error">{{ $errors->first() }}</x-alert>@endif
                @if ($otpStep === 'email')
                    <form method="POST" action="{{ route($otpAuthenticated ? 'account.password.otp' : 'password.otp') }}">
                        @csrf
                        @if ($otpAuthenticated)
                            <p class="small">Email akun: <strong>{{ $otpEmail }}</strong></p>
                        @else
                            <x-form.input name="email" type="email" label="Email akun" required autocomplete="username" />
                        @endif
                        <button type="submit" class="btn btn-primary w-100">Kirim OTP</button>
                    </form>
                @elseif ($otpStep === 'verify')
                    <p class="small">Email akun: <strong>{{ $otpEmail }}</strong></p>
                    <form method="POST" action="{{ route($otpAuthenticated ? 'account.password.verify' : 'password.verify') }}">
                        @csrf
                        <x-form.input name="otp" type="text" label="Kode OTP (6 digit)" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" autofocus />
                        <button class="btn btn-primary w-100" type="submit">Verifikasi OTP</button>
                    </form>
                    <form method="POST" action="{{ route($otpAuthenticated ? 'account.password.otp' : 'password.otp') }}" class="mt-3">
                        @csrf
                        @if (! $otpAuthenticated)<input type="hidden" name="email" value="{{ $otpEmail }}" />@endif
                        <button class="btn btn-outline-primary w-100" type="submit">Kirim ulang OTP</button>
                    </form>
                @else
                    <form method="POST" action="{{ route($otpAuthenticated ? 'account.password.reset' : 'password.reset') }}">
                        @csrf
                        <x-form.input name="password" type="password" label="Password baru" required autocomplete="new-password" autofocus />
                        <x-form.input name="password_confirmation" type="password" label="Konfirmasi password baru" required autocomplete="new-password" />
                        <p class="small text-secondary">Minimal 12 karakter, mengandung huruf besar, huruf kecil, dan angka.</p>
                        <button class="btn btn-primary w-100" type="submit">Simpan password baru</button>
                    </form>
                @endif
                @if (! $otpAuthenticated && $otpStep !== 'email')
                    <form method="POST" action="{{ route('password.change-email') }}" class="mt-3">
                        @csrf
                        <button type="submit" class="btn btn-outline-secondary w-100">Ubah email</button>
                    </form>
                @endif
                <a class="d-inline-block mt-3" href="{{ $otpAuthenticated ? url('/') : route('login') }}">Kembali</a>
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
