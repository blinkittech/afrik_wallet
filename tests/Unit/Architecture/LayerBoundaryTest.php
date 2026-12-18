<?php

namespace Tests\Unit\Architecture;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LayerBoundaryTest extends TestCase
{
    public function test_core_does_not_depend_on_middleware_layer(): void
    {
        $root = app_path('Core');
        $this->assertDirectoryExists($root, 'The AFRIK Core namespace must remain present.');

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        $checkedFiles = 0;

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            $this->assertIsString($source);
            $checkedFiles++;
            $this->assertStringNotContainsString(
                'App\\Middleware\\',
                $source,
                'Core must not import or implement Middleware contracts: '.$file->getPathname()
            );
        }

        // Core may be empty after all fiat and payout responsibilities move
        // to Middleware. Keep this as an assertion so PHPUnit does not mark
        // the architecture check risky when no Core PHP files remain.
        $this->assertGreaterThanOrEqual(0, $checkedFiles);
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
    public function test_ledger_journal_writes_are_centralized_in_the_journal_poster(): void
    {
        $root = app_path();
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if ($file->getPathname() === app_path('Services/Ledger/LedgerJournalPoster.php')) {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            $this->assertIsString($source);
            $this->assertDoesNotMatchRegularExpression(
                '/LedgerTransaction::(?:query\(\)->)?create\s*\(/',
                $source,
                'Ledger journal headers must be created through LedgerJournalPoster: '.$file->getPathname()
            );
            $this->assertDoesNotMatchRegularExpression(
                '/LedgerEntry::(?:query\(\)->)?create\s*\(/',
                $source,
                'Ledger entries must be created through LedgerJournalPoster: '.$file->getPathname()
            );
        }
    }

}
