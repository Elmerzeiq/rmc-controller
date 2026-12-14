<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\PlanningLockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null,
    'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null',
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
    $password = 'Test'.bin2hex(random_bytes(16));
    $users = [];
    foreach (['Admin', 'Warehouse', 'Viewer'] as $role) {
        $user = User::create(['name' => $role, 'email' => strtolower($role).'@auth.invalid',
            'password' => $password, 'is_active' => true]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail());
        $users[$role] = $user;
    }
    $makeRequest = function ($email, $password, $remember = false) use ($app) {
        $request = LoginRequest::create('/login', 'POST', compact('email', 'password', 'remember'));
        $request->setContainer($app)->setRedirector(app('redirect'));
        $request->setLaravelSession(app('session')->driver());
        $request->setUserResolver(fn () => Auth::user());
        $app->instance('request', $request);
        $request->validateResolved();

        return $request;
    };
    $controller = app(AuthenticatedSessionController::class);
    foreach ($users as $role => $user) {
        Auth::logout();
        $request = $makeRequest($user->email, $password, true);
        $request->session()->put('url.intended', route('dashboard'));
        $sessionId = $request->session()->getId();
        $response = $controller->store($request);
        $check(Auth::id() === $user->id, $role.' can log in.');
        $expected = $role === 'Warehouse' ? route('a3-report.index') : route('dashboard');
        $check($response->getTargetUrl() === $expected, $role.' redirects to the appropriate page.');
        $check($request->session()->getId() !== $sessionId, 'Login rotates session ID.');
        $check(! empty($user->fresh()->remember_token), 'Remember me stores a token.');
        $check(DB::table('audit_logs')->where('action', 'login')->where('user_id', $user->id)->exists(),
            'Login is audited.');
        $request->session()->put('logout-check', true);
        $response = $controller->destroy($request);
        $check(Auth::guest() && ! $request->session()->has('logout-check') &&
            $response->getTargetUrl() === route('login'), 'Logout clears auth and session.');
        $check(DB::table('audit_logs')->where('action', 'logout')->where('user_id', $user->id)->exists(),
            'Logout is audited.');
    }
    $user = $users['Admin'];
    $user->update(['is_active' => false]);
    try {
        $makeRequest($user->email, $password)->authenticate();
        throw new RuntimeException('Inactive account was allowed.');
    } catch (ValidationException) {
        $check(Auth::guest(), 'Inactive account is rejected.');
    }
    $user->update(['is_active' => true]);
    RateLimiter::clear($makeRequest($user->email, 'wrong')->throttleKey());
    for ($attempt = 0; $attempt < 5; $attempt++) {
        try {
            $makeRequest($user->email, 'wrong')->authenticate();
            throw new RuntimeException('Wrong password was allowed.');
        } catch (ValidationException) {
            $check(Auth::guest(), 'Wrong password is rejected.');
        }
    }
    $locked = false;
    app('events')->listen(Lockout::class, function () use (&$locked) {
        $locked = true;
    });
    try {
        $makeRequest($user->email, $password)->authenticate();
        throw new RuntimeException('Rate limited account was allowed.');
    } catch (ValidationException) {
        $check($locked && Auth::guest(), 'Sixth attempt is locked even with the correct password.');
    }
    RateLimiter::clear($makeRequest($user->email, $password)->throttleKey());
    $controller->store($makeRequest($user->email, $password));
    $check(Auth::id() === $user->id, 'Login succeeds after clearing the limiter.');
    $check(app('router')->getRoutes()->getByName('login')->getActionName() ===
        AuthenticatedSessionController::class.'@create', 'Login uses the Breeze session controller.');
    echo 'Passed '.$checks." isolated Breeze auth checks.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
} finally {
    auth()->guard('web')->forgetUser();
}
