<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserPasswordService
{
    public function sendOtp(string $email): void
    {
        DB::transaction(function () use ($email) {
            $user = User::where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            if (! $user) {
                return;
            }
            $previous = DB::table('password_reset_tokens')->where('email', $user->email)->first();
            $recent = $previous && $previous->created_at && CarbonImmutable::parse($previous->created_at)->gt(now()->subMinutes(10));
            $saved = $recent ? json_decode($previous->token, true) : null;
            if ($recent && (($saved['attempts'] ?? 0) >= 5 || CarbonImmutable::parse($previous->created_at)->gt(now()->subMinute()))) {
                return;
            }
            $mailer = config('mail.default');
            if (! app()->environment('testing') && ! in_array(config('mail.mailers.'.$mailer.'.transport'), ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
                throw ValidationException::withMessages(['email' => 'Pengiriman email belum dikonfigurasi. Hubungi administrator.']);
            }
            $otp = (string) random_int(100000, 999999);
            DB::table('password_reset_tokens')->updateOrInsert(['email' => $user->email], [
                'token' => json_encode(['hash' => Hash::make($otp), 'attempts' => $saved['attempts'] ?? 0], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            try {
                Mail::raw(
                    'Kode OTP perubahan password Anda: '.$otp."\nBerlaku 10 menit dan hanya dapat digunakan sekali. Jangan bagikan kode ini. Abaikan email ini jika Anda tidak meminta perubahan password.",
                    fn ($message) => $message->to($user->email)->subject('Kode OTP perubahan password'),
                );
            } catch (\Throwable $exception) {
                // Do not expose SMTP credentials or message bodies in a public response.
                throw ValidationException::withMessages(['email' => 'Email OTP belum dapat dikirim. Hubungi administrator atau coba lagi nanti.']);
            }
        });
    }

    public function verifyOtp(string $email, string $otp): string
    {
        $grant = Str::random(64);
        $success = DB::transaction(function () use ($email, $otp, $grant) {
            $user = User::where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            if (! $user) {
                return false;
            }
            $record = DB::table('password_reset_tokens')->where('email', $user->email)->lockForUpdate()->first();
            if (! $record || ! $record->created_at || CarbonImmutable::parse($record->created_at)->lte(now()->subMinutes(10))) {
                return false;
            }
            $saved = json_decode($record->token, true);
            if (! is_array($saved) || ! isset($saved['hash']) || ($saved['attempts'] ?? 0) >= 5) {
                return false;
            }
            if (! Hash::check($otp, $saved['hash'])) {
                $saved['attempts'] = ($saved['attempts'] ?? 0) + 1;
                DB::table('password_reset_tokens')->where('email', $user->email)->update(['token' => json_encode($saved, JSON_THROW_ON_ERROR)]);

                return false;
            }
            // Consume the OTP and replace it with a session-bound, short-lived grant.
            DB::table('password_reset_tokens')->where('email', $user->email)->update([
                'token' => json_encode(['grant' => hash('sha256', $grant)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return true;
        });
        if (! $success) {
            throw ValidationException::withMessages(['otp' => 'OTP tidak valid, kedaluwarsa, atau batas percobaan tercapai. Minta kode baru setelah masa tunggu.']);
        }

        return $grant;
    }

    public function resetWithOtp(string $email, string $otp, string $password): void
    {
        $this->resetVerified($email, $this->verifyOtp($email, $otp), $password);
    }

    public function resetVerified(string $email, string $grant, string $password): void
    {
        $success = DB::transaction(function () use ($email, $grant, $password) {
            $user = User::where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            if (! $user) {
                return false;
            }
            $record = DB::table('password_reset_tokens')->where('email', $user->email)->lockForUpdate()->first();
            $saved = $record ? json_decode($record->token, true) : null;
            if (! $record || ! $record->created_at || CarbonImmutable::parse($record->created_at)->lte(now()->subMinutes(5)) ||
                ! is_array($saved) || ! isset($saved['grant']) || ! hash_equals($saved['grant'], hash('sha256', $grant))) {
                return false;
            }
            $this->reset($user, $password);

            return true;
        });
        if (! $success) {
            throw ValidationException::withMessages(['otp' => 'Verifikasi OTP tidak berlaku. Silakan minta dan verifikasi OTP kembali.']);
        }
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
