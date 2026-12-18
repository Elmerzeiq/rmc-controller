<?php

use App\Models\Role;
use App\Models\User;
use App\Services\PlanningLockService;
use App\Services\UserPasswordService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null, 'session.driver' => 'array',
    'cache.default' => 'array', 'logging.default' => 'null',
]);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});
$checks = 0;
$check = function ($condition, $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $oldPassword = 'OriginalPassword123';
    $newPassword = 'ReplacementPassword456';
    $users = [];
    foreach (['Admin', 'Warehouse', 'Viewer'] as $role) {
        $user = User::create(['name' => $role, 'email' => strtolower($role).'@reset.invalid',
            'password' => $oldPassword, 'is_active' => true]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail());
        $users[$role] = $user;
    }
    $target = $users['Warehouse'];
    $uri = '/users/'.$target->id.'/password';
    $kernel = $app->make(HttpKernel::class);
    $http = function ($actor, $payload) use ($kernel, $uri) {
        Auth::forgetGuards();
        if ($actor) {
            Auth::guard('web')->setUser($actor->fresh());
        }

        return $kernel->handle(Request::create($uri, 'PUT', $payload, [], [], ['HTTP_ACCEPT' => 'application/json']));
    };
    $valid = ['password' => $newPassword, 'password_confirmation' => $newPassword];
    foreach ([null, $users['Warehouse'], $users['Viewer']] as $actor) {
        $response = $http($actor, $valid);
        $check($response->getStatusCode() === ($actor ? 403 : 401), 'Guest and non-admin cannot reset passwords.');
        $check(Hash::check($oldPassword, $target->fresh()->password), 'Denied reset leaves password unchanged.');
    }
    $check($http($users['Admin'], ['password' => 'weak', 'password_confirmation' => 'weak'])->getStatusCode() === 422,
        'Weak passwords are rejected.');
    $check($http($users['Admin'], ['password' => $newPassword, 'password_confirmation' => 'mismatch'])->getStatusCode() === 422,
        'Mismatched confirmation is rejected.');
    config(['mail.default' => 'array']);
    $target->forceFill(['remember_token' => 'old-remember-token'])->save();
    $before = $target->fresh()->getAttributes();
    $check($http($users['Admin'], $valid)->getStatusCode() === 422,
        'Admin cannot set a password directly without OTP.');
    $response = $http($users['Admin'], []);
    $check($response->getStatusCode() === 302 && $target->fresh()->getAttributes() === $before,
        'Admin requests an OTP without changing account data or password.');
    $check(DB::table('password_reset_tokens')->where('email', $target->email)->exists(),
        'Admin request creates an email OTP challenge for the selected user.');
    $page = $kernel->handle(Request::create('/users/'.$target->id, 'GET'));
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Kirim OTP reset password') &&
        ! str_contains($page->getContent(), 'name="password"'), 'User detail offers OTP without a direct password form.');
    $editPage = $kernel->handle(Request::create('/users/'.$target->id.'/edit', 'GET'));
    $check($editPage->getStatusCode() === 200 && ! str_contains($editPage->getContent(), 'name="password"') &&
        ! str_contains($editPage->getContent(), 'name="password_confirmation"'),
        'Edit user page has no direct password fields.');
    $payload = [
        'name' => $target->name, 'email' => $target->email, 'is_active' => true,
        'roles' => $target->roles()->pluck('roles.id')->all(),
        'password' => $newPassword, 'password_confirmation' => $newPassword,
    ];
    $deniedUpdate = $kernel->handle(Request::create('/users/'.$target->id, 'PUT', $payload, [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($deniedUpdate->getStatusCode() === 422 && Hash::check($oldPassword, $target->fresh()->password),
        'Direct password payloads to the user edit endpoint are rejected.');
    config(['session.driver' => 'database']);
    foreach ([$target, $users['Admin']] as $user) {
        DB::table('sessions')->insert(['id' => 'reset-test-'.$user->id, 'user_id' => $user->id,
            'payload' => '', 'last_activity' => time()]);
    }
    app(UserPasswordService::class)->reset($target, 'AnotherPassword789');
    $check(! DB::table('sessions')->where('user_id', $target->id)->exists(),
        'Reset removes target database sessions.');
    $check(DB::table('sessions')->where('user_id', $users['Admin']->id)->exists(),
        'Reset preserves other users sessions.');
    config(['mail.default' => 'array', 'session.driver' => 'array']);
    $otpService = app(UserPasswordService::class);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $readOtp = function () use ($transport) {
        $body = $transport->messages()->last()->getOriginalMessage()->getTextBody();
        if (! preg_match('/\b[0-9]{6}\b/', $body, $match)) {
            throw new RuntimeException('OTP not found in test mail.');
        }

        return $match[0];
    };
    $rejectOtp = function (callable $callback) use ($check) {
        try {
            $callback();
        } catch (ValidationException $exception) {
            $check(true, 'Invalid OTP is rejected.');

            return;
        }
        throw new RuntimeException('Invalid OTP unexpectedly accepted.');
    };
    $otpUser = $users['Viewer']->fresh();
    $otpService->sendOtp($otpUser->email);
    $otp = $readOtp();
    $savedToken = DB::table('password_reset_tokens')->where('email', $otpUser->email)->value('token');
    $check(! str_contains($savedToken, $otp) && Hash::check($otp, json_decode($savedToken, true)['hash']),
        'OTP is mailed and stored only as a hash.');
    $mailCount = $transport->messages()->count();
    $otpService->sendOtp($otpUser->email);
    $check($transport->messages()->count() === $mailCount, 'Resend is limited to once per minute.');
    $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, '000000', 'OtpNewPassword123!'));
    $check(Hash::check($oldPassword, $otpUser->fresh()->password), 'Wrong OTP leaves password unchanged.');
    $otpService->resetWithOtp($otpUser->email, $otp, 'OtpNewPassword123!');
    $check(Hash::check('OtpNewPassword123!', $otpUser->fresh()->password) &&
        ! DB::table('password_reset_tokens')->where('email', $otpUser->email)->exists(),
        'Correct OTP changes password and consumes the code.');
    $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, $otp, 'MustNotChange123!'));
    $otpService->sendOtp($otpUser->email);
    $expiredOtp = $readOtp();
    DB::table('password_reset_tokens')->where('email', $otpUser->email)->update(['created_at' => now()->subMinutes(10)]);
    $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, $expiredOtp, 'MustNotChange123!'));
    $otpService->sendOtp($otpUser->email);
    $lockedOtp = $readOtp();
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, '000000', 'MustNotChange123!'));
    }
    $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, $lockedOtp, 'MustNotChange123!'));
    $check(Hash::check('OtpNewPassword123!', $otpUser->fresh()->password), 'Five failed attempts also block the correct code.');
    $mailCount = $transport->messages()->count();
    $otpService->sendOtp('missing@example.invalid');
    $otpUser->update(['is_active' => false]);
    $otpService->sendOtp($otpUser->email);
    $check($transport->messages()->count() === $mailCount, 'Unknown and inactive accounts receive no OTP.');
    $otpUser->update(['is_active' => true]);
    DB::table('password_reset_tokens')->where('email', $otpUser->email)->delete();
    $otpService->sendOtp($otpUser->email);
    $pendingOtp = $readOtp();
    $otpService->reset($otpUser->fresh(), 'AdminChangedPassword123!');
    $rejectOtp(fn () => $otpService->resetWithOtp($otpUser->email, $pendingOtp, 'MustNotChange123!'));
    auth()->guard('web')->forgetUser();
    $form = $kernel->handle(Request::create('/forgot-password', 'GET'));
    $check($form->getStatusCode() === 200 && str_contains($form->getContent(), 'Langkah 1 dari 3') && ! str_contains($form->getContent(), 'name="password"'), 'Guest OTP form renders.');
    auth()->guard('web')->setUser($users['Admin']->fresh());
    $form = $kernel->handle(Request::create('/account/password', 'GET'));
    $check($form->getStatusCode() === 200 && ! str_contains($form->getContent(), 'name="current_password"'),
        'Authenticated password form uses email OTP without a current password field.');
    $denied = $kernel->handle(Request::create('/account/password/reset', 'POST', [
        'password' => 'SelfChangedPassword123!', 'password_confirmation' => 'SelfChangedPassword123!',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($denied->getStatusCode() === 422 && Hash::check($oldPassword, $users['Admin']->fresh()->password),
        'Changing a password still requires OTP even without a current password.');
    $sent = $kernel->handle(Request::create('/account/password/otp', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($sent->getStatusCode() === 302, 'Authenticated user can request OTP without the current password.');
    $ownOtp = $readOtp();
    $form = $kernel->handle(Request::create('/account/password', 'GET'));
    $check($form->getStatusCode() === 200 && str_contains($form->getContent(), 'Verifikasi OTP') &&
        ! str_contains($form->getContent(), 'name="password"'), 'Password fields are hidden until OTP verification.');
    $bypass = $kernel->handle(Request::create('/account/password/reset', 'POST', [
        'otp' => $ownOtp, 'password' => 'SelfChangedPassword123!', 'password_confirmation' => 'SelfChangedPassword123!',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($bypass->getStatusCode() === 422 && Hash::check($oldPassword, $users['Admin']->fresh()->password),
        'Even a correct OTP cannot bypass the separate verification endpoint.');
    $badVerify = $kernel->handle(Request::create('/account/password/verify', 'POST', ['otp' => '000000'], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($badVerify->getStatusCode() === 422, 'Wrong OTP stays on verification stage.');
    $verified = $kernel->handle(Request::create('/account/password/verify', 'POST', ['otp' => $ownOtp], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($verified->getStatusCode() === 302 && Hash::check($oldPassword, $users['Admin']->fresh()->password),
        'Verification advances the flow without changing the password.');
    $form = $kernel->handle(Request::create('/account/password', 'GET'));
    $check($form->getStatusCode() === 200 && str_contains($form->getContent(), 'name="password"') &&
        ! str_contains($form->getContent(), 'name="otp"'), 'Verified session displays only the new password form.');
    $rejectOtp(fn () => $otpService->verifyOtp($users['Admin']->email, $ownOtp));
    $reset = $kernel->handle(Request::create('/account/password/reset', 'POST', [
        'email' => $otpUser->email,
        'password' => 'SelfChangedPassword123!', 'password_confirmation' => 'SelfChangedPassword123!',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($reset->getStatusCode() === 302 && Hash::check('SelfChangedPassword123!', $users['Admin']->fresh()->password) &&
        Hash::check('AdminChangedPassword123!', $otpUser->fresh()->password),
        'Verified session updates only its own account, ignoring posted email, without resubmitting OTP.');
    Auth::forgetGuards();
    $sent = $kernel->handle(Request::create('/forgot-password/otp', 'POST', ['email' => $otpUser->email], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($sent->getStatusCode() === 302, 'Guest can request a recovery OTP.');
    $recoveryOtp = $readOtp();
    $verified = $kernel->handle(Request::create('/forgot-password/verify', 'POST', ['otp' => $recoveryOtp], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($verified->getStatusCode() === 302, 'Guest verifies OTP before entering a password.');
    $weak = $kernel->handle(Request::create('/forgot-password/reset', 'POST', [
        'password' => 'weak', 'password_confirmation' => 'weak',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($weak->getStatusCode() === 422, 'Password validation still applies after OTP verification.');
    $reset = $kernel->handle(Request::create('/forgot-password/reset', 'POST', [
        'password' => 'RecoveredPassword123!', 'password_confirmation' => 'RecoveredPassword123!',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($reset->getStatusCode() === 302 && Hash::check('RecoveredPassword123!', $otpUser->fresh()->password),
        'Guest completes the three-stage recovery flow.');
    $replay = $kernel->handle(Request::create('/forgot-password/reset', 'POST', [
        'password' => 'ReplayPassword123!', 'password_confirmation' => 'ReplayPassword123!',
    ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($replay->getStatusCode() === 422, 'Consumed verification cannot reset a password again.');
    $otpService->sendOtp($otpUser->email);
    $grant = $otpService->verifyOtp($otpUser->email, $readOtp());
    $rejectOtp(fn () => $otpService->resetVerified($otpUser->email, 'unrelated-session-grant', 'MustNotChange123!'));
    DB::table('password_reset_tokens')->where('email', $otpUser->email)->update(['created_at' => now()->subMinutes(5)]);
    $rejectOtp(fn () => $otpService->resetVerified($otpUser->email, $grant, 'MustNotChange123!'));
    $check(Hash::check('RecoveredPassword123!', $otpUser->fresh()->password),
        'Wrong session grant and expired verification leave the password unchanged.');
    Auth::forgetGuards();
    foreach (['verify', 'password'] as $step) {
        $state = ['email' => 'wrong@example.invalid', 'expires' => now()->addMinutes(10)->timestamp];
        if ($step === 'password') {
            $state['grant'] = 'old-session-grant';
        }
        app('session')->put('password_otp_guest', $state);
        $form = $kernel->handle(Request::create('/forgot-password', 'GET'));
        $check(str_contains($form->getContent(), 'Ubah email'), 'Guest can change email from '.$step.' step.');
        $mailBeforeChange = $transport->messages()->count();
        $response = $kernel->handle(Request::create('/forgot-password/change-email', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $check($response->getStatusCode() === 302 && str_ends_with($response->headers->get('Location'), '/forgot-password'), 'Change email returns to recovery form.');
        $check(!app('session')->has('password_otp_guest') && $transport->messages()->count() === $mailBeforeChange, 'Changing email clears OTP/grant session without sending email.');
        $form = $kernel->handle(Request::create('/forgot-password', 'GET'));
        $check(str_contains($form->getContent(), 'Langkah 1 dari 3') && str_contains($form->getContent(), 'name="email"') && !str_contains($form->getContent(), 'name="otp"'), 'Email can be corrected at the first step.');
        $blocked = $kernel->handle(Request::create('/forgot-password/reset', 'POST', [
            'password' => 'MustNotChange123!', 'password_confirmation' => 'MustNotChange123!',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $check($blocked->getStatusCode() === 422, 'Previous verification cannot be used after changing email.');
    }
    echo 'Passed '.$checks." isolated password reset and email OTP checks.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
} finally {
    auth()->guard('web')->forgetUser();
}
