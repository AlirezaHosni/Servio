<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run tests against anything but the throw-away test database.
     *
     * RefreshDatabase runs `migrate:fresh`: it DROPS EVERY TABLE. phpunit.xml points tests at
     * SQLite in memory, but a cached config (`php artisan optimize` / `config:cache`) wins
     * over phpunit.xml, so tests would use the REAL database from .env. That happened once
     * (2026-11-18): all Servio data in MySQL was wiped. Never again.
     *
     * Why here and not in beforeRefreshingDatabase(): every test class does
     * `use RefreshDatabase`, and a TRAIT's methods override methods INHERITED from a parent
     * class. The trait's own (empty) beforeRefreshingDatabase() silently replaced a guard
     * placed in this class. createApplication() runs before any test trait sets up, and no
     * trait defines it, so nothing can shadow this check.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");
        $environment = $app['config']->get('app.env');

        if ($environment !== 'testing' || $connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                "Refusing to run tests: they would wipe the '{$connection}' database '{$database}' (env: {$environment}). "
                .'Is the config cached? Run `php artisan optimize:clear` and try again.'
            );
        }

        return $app;
    }
}
