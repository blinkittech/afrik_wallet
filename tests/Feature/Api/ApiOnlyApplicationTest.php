<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiOnlyApplicationTest extends TestCase
{
    public function test_application_registers_api_routes_without_browser_auth_routes(): void
    {
        $this->assertTrue(Route::has('api.auth.register'));
        $this->assertTrue(Route::has('api.auth.login'));
        $this->assertFalse(Route::has('login'));
        $this->assertFalse(Route::has('register'));
        $this->assertFalse(Route::has('password.request'));
    }
}
