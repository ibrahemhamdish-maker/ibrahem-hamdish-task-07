<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Policies\AppointmentPolicy;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // No application services require manual registration at this stage.
    }

    public function boot(): void
    {
        Gate::policy(Appointment::class, AppointmentPolicy::class);

        Gate::define('manage-clinic-access', function (User $user): bool {
            return $user->hasRole('admin') && $user->hasPermissionTo('roles.manage');
        });
    }
}
