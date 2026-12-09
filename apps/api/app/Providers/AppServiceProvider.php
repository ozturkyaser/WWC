<?php

namespace App\Providers;

use App\Services\Migration\CloneSourceInstaller;
use App\Services\Migration\HttpMigrationProbe;
use App\Services\Migration\MigrationProbe;
use App\Services\Migration\MigrationSourceInstaller;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MigrationProbe::class, HttpMigrationProbe::class);
        $this->app->bind(MigrationSourceInstaller::class, CloneSourceInstaller::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
