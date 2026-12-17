<?php

use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdminSeeder;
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
$initial = AdminSeeder::INITIAL_ADMIN;
$password = $initial['password'];
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null, 'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null',
    'hashing.bcrypt.rounds' => 4]);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(\App\Services\PlanningLockService::class, new class extends \App\Services\PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--seed' => true, '--force' => true]) === 0,
        'The deployment migrate --seed command succeeds from an empty database.');
    $output = Artisan::output();
    $admin = User::with('roles')->sole();
    $check($admin->email === $initial['email'] && $admin->name === $initial['name'] && $admin->is_active && $admin->hasRole('Admin'),
        'Exactly one active initial admin is created from AdminSeeder credentials without environment configuration.');
    $check($admin->password !== $password && Hash::check($password, $admin->password), 'Initial password is stored as a valid hash.');
    $check($admin->hasPermission('dashboard.view') && $admin->hasPermission('import.manage'), 'Initial admin has application permissions.');
    $check(! str_contains($output, $password), 'Seeding never prints the password.');
    $hash = $admin->password;
    $check(Artisan::call('db:seed', ['--force' => true]) === 0 && User::count() === 1 && $admin->fresh()->password === $hash,
        'Repeated deployment seeding neither duplicates the admin nor changes the password.');

    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle(Request::create('/login', 'POST', ['email' => $initial['email'], 'password' => $password], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($response->getStatusCode() === 302 && Auth::user()?->id === $admin->id, 'The seeded credentials can log in through the real login endpoint.');
    $check(! str_contains(DB::table('audit_logs')->get()->toJson(), $password), 'Login audit does not contain the plaintext password.');
    Auth::guard('web')->forgetUser();

    $replacement = 'Changed'.bin2hex(random_bytes(10)).'8!';
    $admin->update(['name' => 'Renamed administrator', 'email' => 'renamed@example.invalid', 'password' => $replacement, 'remember_token' => 'preserved-session-token']);
    $saved = $admin->fresh()->getAttributes();
    config(['rmc.admin_name' => 'New bootstrap name', 'rmc.admin_email' => 'other-admin@example.invalid', 'rmc.admin_password' => null]);
    app(AdminSeeder::class)->run();
    $check(User::count() === 1 && $admin->fresh()->getAttributes() === $saved,
        'Changed bootstrap config or removed bootstrap secret never overwrites an existing admin.');
    $admin->update(['is_active' => false]);
    app(AdminSeeder::class)->run();
    $check(User::count() === 1 && ! $admin->fresh()->is_active, 'Seeding respects intentionally disabled admin accounts.');
    $admin->update(['is_active' => true]);
    $viewer = User::create(['name' => 'Existing viewer', 'email' => 'viewer@example.invalid', 'password' => $replacement, 'is_active' => true]);
    $viewer->roles()->attach(Role::where('name', 'Viewer')->sole());
    app(AdminSeeder::class)->run();
    $check(User::count() === 2 && $viewer->fresh()->hasRole('Viewer'), 'Seeding preserves other existing users.');

    $configBefore = config('rmc');
    foreach ([
        ['password' => null], ['password' => 'Short7!'], ['password' => 'onlylowercasecharacters'],
        ['email' => 'not-an-email', 'password' => $password], ['name' => '', 'password' => $password],
        ['email' => $viewer->email, 'password' => $password],
    ] as $invalid) {
        DB::beginTransaction();
        try {
            $admin->roles()->detach();
            $candidate = [...$initial, ...$invalid];
            $app->instance(AdminSeeder::class, new class($candidate) extends AdminSeeder
            {
                public function __construct(private array $candidate) {}

                protected function credentials(): array
                {
                    return $this->candidate;
                }
            });
            $before = User::orderBy('id')->get()->map->getAttributes()->all();
            $rejected = false;
            try {
                app(AdminSeeder::class)->run();
            } catch (RuntimeException $error) {
                $rejected = true;
                $check(! str_contains($error->getMessage(), $password), 'Invalid setup errors do not disclose a configured password.');
            }
            $check($rejected && User::orderBy('id')->get()->map->getAttributes()->all() === $before &&
                ! User::whereHas('roles', fn ($q) => $q->where('name', 'Admin'))->exists(),
                'Invalid bootstrap configuration or an occupied email cannot create or promote an account.');
        } finally {
            DB::rollBack();
            config(['rmc' => $configBefore]);
            $app->forgetInstance(AdminSeeder::class);
        }
    }
    $check($admin->fresh()->hasRole('Admin') && Hash::check($replacement, $admin->fresh()->password), 'Validation checks leave the existing admin credentials unchanged.');
    echo 'Passed '.$checks." isolated admin seeder checks.\n";
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error.PHP_EOL);
    $failed = true;
} finally {
    Auth::guard('web')->forgetUser();
}
if (isset($failed)) {
    exit(1);
}
