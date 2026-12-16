<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Prevent database refreshes from running against an unintended database.
     *
     * This executes before RefreshDatabase invokes migrate:fresh.
     */
    protected function beforeRefreshingDatabase()
    {
        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");
        $url = config("database.connections.{$connection}.url");

        $safe = app()->environment('testing')
            && (bool) env('AFRIK_ALLOW_TEST_DB_REFRESH', false)
            && $connection === 'pgsql'
            && $database === 'afrik_wallet_test'
            && ($url === null || $url === '');

        if (! $safe) {
            throw new RuntimeException(
                'Database refresh refused. PHPUnit must target the dedicated PostgreSQL database afrik_wallet_test with AFRIK_ALLOW_TEST_DB_REFRESH=true.'
            );
        }
    }
}