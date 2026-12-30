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
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function passwordForm(Request $request): View
    {
        if ($request->user()) {
            abort_unless($request->user()->is_active, 403);

            return view('auth.password');
        }

        return view('auth.login', ['passwordHelp' => true]);
    }

    public function updatePassword(Request $request, UserPasswordService $passwords): RedirectResponse
    {
        abort_unless($request->user()->is_active, 403);
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(12)->mixedCase()->numbers()],
        ]);
        $passwords->change($request->user(), $data['current_password'], $data['password']);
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
