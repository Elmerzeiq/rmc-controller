<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResetUserPasswordRequest;
use App\Models\User;
use App\Services\UserPasswordService;
use Illuminate\Http\RedirectResponse;

class UserPasswordResetController extends Controller
{
    public function __invoke(ResetUserPasswordRequest $request, User $user, UserPasswordService $passwords): RedirectResponse
    {
        abort_unless($user->is_active, 422, 'Akun tidak aktif.');
        $passwords->sendOtp($user->email);

        return redirect()->route('users.show', $user)->with('success', 'Permintaan OTP reset password diproses untuk email pengguna. Password belum berubah. Pengguna dapat memasukkan OTP melalui menu Lupa password di halaman login atau Ganti password setelah login.');
    }
}
