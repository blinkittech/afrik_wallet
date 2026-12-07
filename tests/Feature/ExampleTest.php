<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_does_not_expose_a_web_homepage(): void
    {
        $response = $this->get('/');

        $response->assertNotFound();
    }
}
