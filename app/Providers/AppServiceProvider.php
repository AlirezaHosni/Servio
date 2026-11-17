<?php

namespace App\Providers;

use App\Services\Ssh\PhpseclibConnectionFactory;
use App\Services\Ssh\SshConnectionFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // "When someone asks for an SshConnectionFactory, give them the phpseclib one."
        // Tests replace this binding with a fake: $this->app->instance(SshConnectionFactory::class, $fake)
        $this->app->bind(SshConnectionFactory::class, PhpseclibConnectionFactory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
