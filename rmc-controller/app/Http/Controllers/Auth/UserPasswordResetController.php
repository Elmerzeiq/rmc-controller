<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResetUserPasswordRequest;
use App\Models\User;
use App\Services\UserPasswordService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class UserPasswordResetController extends Controller
{
    public function __invoke(ResetUserPasswordRequest $request, User $user, UserPasswordService $passwords): RedirectResponse
    {
        abort_unless($user->is_active, 422, 'Akun tidak aktif.');
        $passwords->reset($user, $request->validated('password'));
        if ((int) $user->id === (int) $request->user()->id) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', 'Password berhasil direset. Silakan masuk kembali.');
        }

        return redirect()->route('users.show', $user)->with('success', 'Password pengguna berhasil direset. Sampaikan password baru melalui jalur internal yang aman.');
    }
}
