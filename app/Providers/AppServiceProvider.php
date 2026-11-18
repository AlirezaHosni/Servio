<?php

namespace App\Providers;

use App\Services\Claude\AnthropicClaudeGateway;
use App\Services\Claude\ClaudeGateway;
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

        // Same pattern for Claude. A closure because the real gateway needs the config array;
        // tests replace it: $this->app->instance(ClaudeGateway::class, new FakeClaudeGateway)
        $this->app->bind(ClaudeGateway::class, fn () => new AnthropicClaudeGateway(config('services.anthropic')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
