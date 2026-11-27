<?php

namespace App\Providers;

use App\Database\Db2Connection;
use Illuminate\Support\Facades\DB;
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
        DB::extend('db2', fn (array $config, string $name) => Db2Connection::fromConfig(['name' => $name] + $config));
    }
}
