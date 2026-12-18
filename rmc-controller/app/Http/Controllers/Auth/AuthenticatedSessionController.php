<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuditLogService;
use App\Services\UserPasswordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    private function otpSessionKey(Request $request): string
    {
        return $request->user() ? 'password_otp_account' : 'password_otp_guest';
    }

    private function otpState(Request $request): ?array
    {
        $key = $this->otpSessionKey($request);
        $state = $request->session()->get($key);
        if (! is_array($state) || ($state['expires'] ?? 0) <= now()->timestamp ||
            ($request->user() && (! $request->user()->is_active || ($state['email'] ?? null) !== $request->user()->email))) {
            $request->session()->forget($key);

            return null;
        }

        return $state;
    }

    public function passwordForm(Request $request): View
    {
        $state = $this->otpState($request);

        return view('auth.login', [
            'passwordOtp' => true, 'otpAuthenticated' => $request->user() !== null,
            'otpStep' => isset($state['grant']) ? 'password' : ($state ? 'verify' : 'email'),
            'otpEmail' => $state['email'] ?? $request->user()?->email,
        ]);
    }

    public function changePasswordEmail(Request $request): RedirectResponse
    {
        $email = $request->session()->get('password_otp_guest.email');
        $request->session()->forget(['password_otp_guest', 'status', 'errors', '_old_input']);
        $request->session()->regenerate();

        return redirect()->route('password.request')->withInput(['email' => $email]);
    }
    public function sendPasswordOtp(Request $request, UserPasswordService $passwords): RedirectResponse
    {
        if ($request->user()) {
            abort_unless($request->user()->is_active, 403);
            $email = $request->user()->email;
        } else {
            $email = $request->validate(['email' => ['required', 'string', 'email', 'max:255']])['email'];
        }
        $passwords->sendOtp($email);
        $request->session()->put($this->otpSessionKey($request), ['email' => $email, 'expires' => now()->addMinutes(10)->timestamp]);

        return redirect()->route($request->user() ? 'account.password' : 'password.request')
            ->with('status', 'Jika email terdaftar dan akun aktif, OTP dikirim. Masukkan kode untuk melanjutkan. Kode berlaku 10 menit; pengiriman ulang menunggu 60 detik.');
    }

    public function verifyPasswordOtp(Request $request, UserPasswordService $passwords): RedirectResponse
    {
        $state = $this->otpState($request);
        if (! $state || isset($state['grant'])) {
            throw ValidationException::withMessages(['otp' => 'Silakan kirim OTP terlebih dahulu atau lanjutkan ke pengisian password baru.']);
        }
        $data = $request->validate(['otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D']]);
        $grant = $passwords->verifyOtp($state['email'], $data['otp']);
        $request->session()->regenerate();
        $request->session()->put($this->otpSessionKey($request), [
            'email' => $state['email'], 'grant' => $grant, 'expires' => now()->addMinutes(5)->timestamp,
        ]);

        return redirect()->route($request->user() ? 'account.password' : 'password.request')
            ->with('status', 'OTP berhasil diverifikasi. Masukkan password baru dalam 5 menit.');
    }

    public function resetPasswordOtp(Request $request, UserPasswordService $passwords): RedirectResponse
    {
        $state = $this->otpState($request);
        if (! $state || ! isset($state['grant'])) {
            throw ValidationException::withMessages(['otp' => 'Verifikasi OTP terlebih dahulu sebelum mengisi password baru.']);
        }
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', Password::min(12)->mixedCase()->numbers()],
        ]);
        $passwords->resetVerified($state['email'], $state['grant'], $data['password']);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Password berhasil diubah. Silakan masuk dengan password baru.');
    }

    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        app(AuditLogService::class)->record('login', $request->user());

        if (! $request->user()->can('dashboard.view') && $request->user()->can('a3.view')) {
            $request->session()->forget('url.intended');

            return redirect()->route('a3-report.index');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        app(AuditLogService::class)->record('logout', $request->user());
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
