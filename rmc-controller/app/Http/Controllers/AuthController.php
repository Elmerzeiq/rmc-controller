<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function create()
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request)
    {
        $key = mb_strtolower($request->string('email')).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Terlalu banyak percobaan. Coba lagi dalam '.RateLimiter::availableIn($key).' detik.',
            ]);
        }
        if (! Auth::attempt([...$request->validated(), 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'Email atau password salah, atau akun nonaktif.']);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        app(AuditLogService::class)->record('login', $request->user());

        if (! $request->user()->can('dashboard.view') && $request->user()->can('a3.view')) {
            $request->session()->forget('url.intended');

            return redirect()->route('a3-report.index');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request)
    {
        app(AuditLogService::class)->record('logout', $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
