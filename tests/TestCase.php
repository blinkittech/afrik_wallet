<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Allow RefreshDatabase to reset only the explicitly designated local test
     * database. This prevents a test run from accidentally wiping development
     * or production data.
     */
    protected function beforeRefreshingDatabase()
    {
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if (! app()->environment('testing')) {
            throw new RuntimeException(
                'Database refresh is permitted only when APP_ENV=testing.'
            );
        }

        if ($connection !== 'pgsql') {
            throw new RuntimeException(
                'Afrik Wallet Core tests must use the PostgreSQL connection.'
            );
        }

        if ($database !== 'afrik_test') {
            throw new RuntimeException(
                'Database refresh blocked. PHPUnit may only reset the dedicated afrik_test database.'
            );
        }
    }
}
