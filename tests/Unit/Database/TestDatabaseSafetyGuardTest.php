<?php

namespace Tests\Unit\Database;

use RuntimeException;
use Tests\TestCase;

class TestDatabaseSafetyGuardTest extends TestCase
{
    public function test_database_refresh_guard_accepts_only_the_dedicated_testing_database(): void
    {
        config(['app.env' => 'testing']);
        $this->app->detectEnvironment(static fn () => 'testing');
        putenv('AFRIK_ALLOW_TEST_DB_REFRESH=true');
        $_ENV['AFRIK_ALLOW_TEST_DB_REFRESH'] = 'true';
        $_SERVER['AFRIK_ALLOW_TEST_DB_REFRESH'] = 'true';

        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.database' => 'afrik_wallet_test',
            'database.connections.pgsql.url' => '',
        ]);

        $method = new \ReflectionMethod(\Tests\TestCase::class, 'beforeRefreshingDatabase');
        $method->setAccessible(true);
        $method->invoke($this);
        $this->assertTrue(true);
    }

    public function test_database_refresh_guard_rejects_a_non_test_database(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.database' => 'afrik_wallet',
            'database.connections.pgsql.url' => '',
        ]);

        $method = new \ReflectionMethod(\Tests\TestCase::class, 'beforeRefreshingDatabase');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $method->invoke($this);
    }
}
