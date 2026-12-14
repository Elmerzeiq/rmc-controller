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
    $target->forceFill(['remember_token' => 'old-remember-token'])->save();
    $before = $target->fresh()->only(['name', 'email', 'warehouse_id', 'is_active']);
    $roles = $target->roles()->pluck('roles.id')->all();
    $response = $http($users['Admin'], $valid);
    $check($response->getStatusCode() === 302, 'Admin can reset another user password.');
    $target->refresh();
    $check(Hash::check($newPassword, $target->password) && ! Hash::check($oldPassword, $target->password),
        'Password hash accepts only the replacement password.');
    $check($target->remember_token !== 'old-remember-token', 'Reset rotates remember token.');
    $check($before === $target->only(array_keys($before)) && $roles === $target->roles()->pluck('roles.id')->all(),
        'Reset preserves account metadata and roles.');
    $audit = DB::table('audit_logs')->where('action', 'user.password_reset')->first();
    $check($audit && $audit->user_id === $users['Admin']->id && (int) $audit->entity_id === $target->id,
        'Audit identifies Admin and target user.');
    $check(! str_contains(json_encode($audit), $newPassword) && ! str_contains(json_encode($audit), $target->password),
        'Audit does not contain passwords or their hashes.');
    $check($http($users['Admin'], [])->getStatusCode() === 422, 'Missing password is rejected.');
    $page = $kernel->handle(Request::create('/users/'.$target->id, 'GET'));
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Reset password pengguna') &&
        str_contains($page->getContent(), route('users.password.reset', $target)),
        'Admin user detail renders the reset password form.');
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
    echo 'Passed '.$checks." isolated Admin password reset checks.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
} finally {
    auth()->guard('web')->forgetUser();
}
