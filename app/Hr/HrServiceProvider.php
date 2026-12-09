<?php

namespace App\Hr;

use App\Hr\Support\HrGateway;
use Illuminate\Support\ServiceProvider;

class HrServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/hr.php', 'hr');

        $this->app->singleton(HrGateway::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../../config/hr.php' => config_path('hr.php'),
        ], 'hr-config');
    }
}
