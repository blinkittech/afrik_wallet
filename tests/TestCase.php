<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Developer API tests must exercise explicit key-bound environments,
        // not depend on the production process-wide Bitcoin default or real RPC
        // credentials. These loopback-only fake values satisfy configuration
        // readiness checks without making any network request.
        config([
            'bitcoin.networks.main.enabled' => true,
            'bitcoin.networks.main.url' => 'http://127.0.0.1:8332',
            'bitcoin.networks.main.username' => 'phpunit-mainnet-user',
            'bitcoin.networks.main.password' => 'phpunit-mainnet-password',
            'bitcoin.networks.testnet4.enabled' => true,
            'bitcoin.networks.testnet4.url' => 'http://127.0.0.1:48332',
            'bitcoin.networks.testnet4.username' => 'phpunit-testnet4-user',
            'bitcoin.networks.testnet4.password' => 'phpunit-testnet4-password',
        ]);
    }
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