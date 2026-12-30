<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserPasswordService
{
    public function change(User $user, string $currentPassword, string $password): void
    {
        DB::transaction(function () use ($user, $currentPassword, $password) {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            abort_unless($locked->is_active, 403);
            if (! Hash::check($currentPassword, $locked->password)) {
                throw ValidationException::withMessages(['current_password' => 'Password lama tidak sesuai.']);
            }
            $this->reset($locked, $password);
        });
    }

    public function reset(User $user, string $password): void
    {
        DB::transaction(function () use ($user, $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            app(AuditLogService::class)->record('user.password_reset', $user);
        });

        event(new PasswordReset($user));
    }
}
