<?php

namespace App\Providers;

use App\Models\Permission;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();
        foreach (array_keys(Permission::LABELS) as $permission) {
            Gate::define($permission, fn ($user) => $user->hasPermission($permission));
        }
        Gate::define('notifications.view', fn ($user) => $user->hasPermission('import.view') || $user->hasPermission('a3.view'));
        Gate::define('admin', fn ($user) => $user->is_active && $user->hasRole('Admin'));
        Blade::directive(
            'integer',
            fn ($value) => "<?php echo ($value) === null ? '—' : number_format((float) ($value), 0, ',', '.'); ?>",
        );
        Blade::directive(
            'number',
            fn ($value) => "<?php echo ($value) === null ? '—' : number_format((float) ($value), 2, ',', '.'); ?>",
        );
    }
}
