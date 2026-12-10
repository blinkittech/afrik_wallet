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
        throw new RuntimeException(
            'Automatic database refresh is disabled. Tests must use an explicitly prepared test database.'
        );
    }
}