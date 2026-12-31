<?php

namespace App\Providers;

use App\Auth\OpenAccountProvider;
use App\Modules\Core\Encryption\CleanPostgresConnection;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('pgsql', fn (...$arguments) => new CleanPostgresConnection(...$arguments));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::provider('open-accounts', fn (Application $app, array $config) => new OpenAccountProvider($app->make('hash'), $config['model']));
    }
}
