<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogService;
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
        $user = User::create(['name' => $role, 'email' => strtolower($role).'@reset.invalid', 'password' => $oldPassword, 'is_active' => true]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail());
        $users[$role] = $user;
    }
    config(['mail.default' => 'array']);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $target = $users['Warehouse'];
    $kernel = $app->make(HttpKernel::class);
    $http = function ($actor, string $uri, string $method = 'GET', array $payload = []) use ($kernel) {
        app('session')->flush();
        app('cache')->flush(); // Isolate validation cases from the separately tested rate limiter.
        Auth::forgetGuards();
        if ($actor) {
            Auth::guard('web')->setUser($actor->fresh());
        }

        return $kernel->handle(Request::create($uri, $method, $payload, [], [], ['HTTP_ACCEPT' => 'application/json']));
    };
    $valid = ['current_password' => $oldPassword, 'password' => $newPassword, 'password_confirmation' => $newPassword];
    $uri = '/users/'.$target->id.'/password';
    foreach ([null, $target, $users['Viewer']] as $actor) {
        $check($http($actor, $uri, 'PUT', $valid)->getStatusCode() === ($actor ? 403 : 401), 'Only Admin may reset another user.');
        $check(Hash::check($oldPassword, $target->fresh()->password), 'Unauthorized reset leaves password unchanged.');
    }
    $check($http(null, '/account/password', 'PUT', $valid)->getStatusCode() === 401, 'Guest cannot change an account password.');
    $page = $http($target, '/account/password');
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'name="current_password"') && ! str_contains($page->getContent(), 'name="otp"'), 'Account form requests current password instead of OTP.');
    foreach ([
        array_diff_key($valid, ['current_password' => true]),
        [...$valid, 'current_password' => 'WrongPassword123'],
        [...$valid, 'password' => 'weak', 'password_confirmation' => 'weak'],
        [...$valid, 'password_confirmation' => 'MismatchPassword123'],
        [...$valid, 'password' => $oldPassword, 'password_confirmation' => $oldPassword],
    ] as $invalid) {
        $check($http($target, '/account/password', 'PUT', $invalid)->getStatusCode() === 422, 'Invalid change request rejected.');
        $check(Hash::check($oldPassword, $target->fresh()->password), 'Invalid change does not write a password.');
    }
    $changed = $http($target, '/account/password', 'PUT', [...$valid, 'email' => $users['Viewer']->email, 'user_id' => $users['Viewer']->id]);
    $check($changed->getStatusCode() === 302 && str_ends_with($changed->headers->get('Location'), '/login'), 'Password change requires a fresh login.');
    $check(Hash::check($newPassword, $target->fresh()->password), 'Password is changed for the authenticated account.');
    $check(Hash::check($oldPassword, $users['Viewer']->fresh()->password), 'Injected email or ID cannot change another account.');
    $check(! Auth::guard('web')->check(), 'Current session is logged out after change.');
    $check($http(null, '/login', 'POST', ['email' => $target->email, 'password' => $oldPassword])->getStatusCode() === 422, 'Old password cannot log in.');
    $check($http(null, '/login', 'POST', ['email' => $target->email, 'password' => $newPassword])->getStatusCode() === 302, 'New password can log in.');
    foreach ([
        array_diff_key($valid, ['current_password' => true]),
        [...$valid, 'current_password' => 'WrongAdminPassword123'],
        [...$valid, 'password' => 'weak', 'password_confirmation' => 'weak'],
        [...$valid, 'password_confirmation' => 'MismatchPassword123'],
    ] as $invalid) {
        $check($http($users['Admin'], $uri, 'PUT', $invalid)->getStatusCode() === 422, 'Admin must reconfirm own password and supply a valid replacement.');
    }
    $adminNew = 'AdminReplacement789';
    $response = $http($users['Admin'], $uri, 'PUT', [...$valid, 'password' => $adminNew, 'password_confirmation' => $adminNew]);
    $check($response->getStatusCode() === 302 && Hash::check($adminNew, $target->fresh()->password), 'Admin resets the selected account without sending email.');
    $check(Auth::id() === $users['Admin']->id, 'Resetting another user preserves the Admin session.');
    $page = $http($users['Admin'], '/users/'.$target->id);
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Password Admin Anda') && str_contains($page->getContent(), 'name="password"'), 'Admin detail form supplies the new reset flow.');
    $help = $http(null, '/forgot-password');
    $check($help->getStatusCode() === 200 && str_contains($help->getContent(), 'Hubungi administrator') && ! str_contains($help->getContent(), 'Kirim OTP'), 'Forgot password directs users to Admin.');
    foreach (['/forgot-password/otp', '/forgot-password/verify', '/forgot-password/reset', '/account/password/otp', '/account/password/verify', '/account/password/reset'] as $removed) {
        $check(in_array($http($target, $removed, 'POST', $valid)->getStatusCode(), [404, 405], true), 'Old OTP endpoint cannot change a password.');
    }
    $target->update(['is_active' => false]);
    $check($http($users['Admin'], $uri, 'PUT', $valid)->getStatusCode() === 422, 'Admin cannot reset an inactive account.');
    $check($http($target, '/account/password', 'PUT', $valid)->getStatusCode() === 403, 'Inactive user cannot change a password.');
    $target->update(['is_active' => true]);
    config(['session.driver' => 'database']);
    foreach ([$target, $users['Admin']] as $user) {
        DB::table('sessions')->insert(['id' => 'reset-test-'.$user->id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }
    DB::table('password_reset_tokens')->insert(['email' => $target->email, 'token' => 'legacy-token', 'created_at' => now()]);
    $remember = $target->fresh()->remember_token;
    app(UserPasswordService::class)->reset($target->fresh(), $newPassword);
    $check(! DB::table('sessions')->where('user_id', $target->id)->exists(), 'Reset revokes target database sessions.');
    $check(DB::table('sessions')->where('user_id', $users['Admin']->id)->exists(), 'Other users sessions remain intact.');
    $check(! DB::table('password_reset_tokens')->where('email', $target->email)->exists(), 'Legacy OTP and reset grants are invalidated.');
    $check($target->fresh()->remember_token !== $remember, 'Remember token rotates.');
    $audit = DB::table('audit_logs')->where('action', 'user.password_reset')->get()->toJson();
    $check($audit !== '[]' && ! str_contains($audit, $newPassword) && ! str_contains($audit, $adminNew), 'Audit contains no plaintext passwords.');
    config(['session.driver' => 'array']);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'user.password_reset') {
                throw new RuntimeException('Injected audit failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        app(UserPasswordService::class)->change($target->fresh(), $newPassword, $adminNew);
        throw new RuntimeException('Failure not injected');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'Injected audit failure', 'Audit failure is propagated.');
    }
    $check(Hash::check($newPassword, $target->fresh()->password), 'Audit failure rolls back the password change.');
    $app->offsetUnset(AuditLogService::class);
    // Repeated wrong current passwords are throttled by the actual route.
    $http($target, '/account/password');
    for ($i = 0; $i < 6; $i++) {
        $limited = $kernel->handle(Request::create('/account/password', 'PUT', [...$valid, 'current_password' => 'WrongPassword123'], [], [], ['HTTP_ACCEPT' => 'application/json']));
    }
    $check($limited->getStatusCode() === 429, 'Current-password attempts are rate limited.');
    $check($transport->messages()->isEmpty(), 'Password workflows never send mail.');
    echo 'Passed '.$checks." isolated password change and Admin reset checks without SMTP.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    Auth::forgetGuards();
}
