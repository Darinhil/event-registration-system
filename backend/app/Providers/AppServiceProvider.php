<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use App\Models\User;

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
        Gate::define('manage-events', fn (User $user): bool => in_array($user->role, ['admin', 'event_admin'], true));
        Gate::define('use-personnel-portal', fn (User $user): bool => $user->isStaff());
        Gate::define('manage-admin-accounts', fn (User $user): bool => $user->isMasterAdmin());
    }
}
