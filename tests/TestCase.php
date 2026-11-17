<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Set up the test environment before each test, guarding database safety before traits/migrations run.
     */
    protected function setUpTheTestEnvironment(): void
    {
        Facade::clearResolvedInstances();

        if (! $this->app) {
            $this->refreshApplication();

            ParallelTesting::callSetUpTestCaseCallbacks($this);
        }

        static::assertDatabaseIsSafe($this->app);

        $this->setUpTraits();

        foreach ($this->afterApplicationCreatedCallbacks as $callback) {
            $callback();
        }

        Model::setEventDispatcher($this->app['events']);

        $this->setUpHasRun = true;
    }

    /**
     * Ensure tests only run against safe scratch or in-memory databases.
     *
     * @throws RuntimeException
     */
    public static function assertDatabaseIsSafe($app = null): void
    {
        $default = $app ? $app['config']->get('database.default') : config('database.default');
        $connectionConfig = $app ? $app['config']->get("database.connections.{$default}", []) : config("database.connections.{$default}", []);
        $driver = strtolower($connectionConfig['driver'] ?? $default ?? '');
        $database = (string) ($connectionConfig['database'] ?? '');

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (! str_contains(strtolower($database), 'scratch')) {
                throw new RuntimeException(
                    "Test database safety guard: refusing to run tests on {$driver} database '{$database}'. Database name must contain 'scratch' (e.g. 'pdf_upload_scratch') to prevent touching non-test databases."
                );
            }
        } elseif ($driver === 'sqlite') {
            if ($database !== ':memory:') {
                throw new RuntimeException(
                    "Test database safety guard: refusing to run tests on SQLite database '{$database}'. SQLite database must be ':memory:' to prevent writing persistent test files."
                );
            }
        }
    }
}
