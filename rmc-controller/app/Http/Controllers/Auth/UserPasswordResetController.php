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
        $passwords->reset($user, $request->validated('password'));

        return redirect()->route('users.show', $user)->with('success', 'Password pengguna berhasil direset.');
    }
}
