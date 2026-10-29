<?php

namespace App\Providers;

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
        \Illuminate\Pagination\Paginator::useBootstrapFive();
        foreach (['dashboard.view','master.view','master.manage','import.view','import.manage','planning.view','planning.manage','calculation.view','calculation.manage','forecast.view','forecast.manage','report.view','audit.view'] as $permission) {
            \Illuminate\Support\Facades\Gate::define($permission, fn ($user) => $user->hasPermission($permission));
        }
        \Illuminate\Support\Facades\Blade::directive('number', fn ($value) => "<?php echo ($value) === null ? '—' : number_format((float) ($value), 2, ',', '.'); ?>");
    }
}
