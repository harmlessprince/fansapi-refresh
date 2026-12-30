<?php

namespace App\Providers;

use App\Upstream\EnvHeaderProvider;
use App\Upstream\HeaderProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // the live call's headers come from .env; bind another HeaderProvider here to get them elsewhere
        $this->app->bind(HeaderProvider::class, EnvHeaderProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
