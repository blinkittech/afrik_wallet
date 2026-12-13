<?php

namespace Tests\Unit\Architecture;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LayerBoundaryTest extends TestCase
{
    public function test_core_does_not_depend_on_middleware_layer(): void
    {
        $root = app_path('Core');
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            $this->assertIsString($source);
            $this->assertStringNotContainsString(
                'App\\Middleware\\',
                $source,
                'Core must not import or implement Middleware contracts: '.$file->getPathname()
            );
        }
    }

    public function test_application_services_do_not_depend_on_legacy_node_transport_clients(): void
    {
        $root = app_path('Services');
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (in_array($file->getFilename(), ['BitcoinRpcClient.php', 'LndRestClient.php'], true)) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            $this->assertIsString($source);
            $this->assertStringNotContainsString('use App\\Services\\Bitcoin\\BitcoinRpcClient;', $source);
            $this->assertStringNotContainsString('use App\\Services\\Lightning\\LndRestClient;', $source);
        }
    }

    public function test_every_developer_v1_route_except_identity_context_requires_a_scope(): void
    {
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            if ($uri === 'api/v1/me') {
                continue;
            }

            $middleware = $route->gatherMiddleware();
            $hasScope = collect($middleware)->contains(
                fn (string $name): bool => str_contains($name, 'EnsureDeveloperApiScope:')
            );

            $this->assertTrue(
                $hasScope,
                sprintf('Developer API route [%s %s] must declare a scope.', implode('|', $route->methods()), $uri)
            );
        }
    }
}
