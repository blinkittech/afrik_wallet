<?php

namespace Tests\Unit\Lightning;

use Tests\TestCase;

class LightningWalletServiceDecompositionTest extends TestCase
{
    public function test_compatibility_facade_composes_four_lightning_domain_modules(): void
    {
        $service = file_get_contents(app_path('Services/Lightning/LightningWalletService.php'));

        foreach ([
            'LightningInvoiceOperations',
            'LightningPaymentAuthorization',
            'LightningPaymentExecution',
            'LightningPaymentReconciliation',
        ] as $trait) {
            $this->assertStringContainsString($trait, $service);
            $traitPath = app_path('Services/Lightning/Concerns/'.$trait.'.php');
            $this->assertFileExists($traitPath);
            $this->assertStringContainsString('trait '.$trait, file_get_contents($traitPath));
        }
    }

    public function test_lightning_public_entry_points_remain_on_the_compatibility_facade(): void
    {
        $service = file_get_contents(app_path('Services/Lightning/LightningWalletService.php'));

        foreach ([
            'createReceiveInvoice', 'prepareOutgoing', 'authorizeAndSend',
            'refreshIncomingInvoice', 'cancelReceiveInvoice',
            'refreshOutgoingPayment', 'reconcile', 'isReady',
        ] as $method) {
            $this->assertStringContainsString($method, $service.$this->traitSources());
        }
    }

    private function traitSources(): string
    {
        $directory = app_path('Services/Lightning/Concerns');
        return implode('\n', array_map(
            static fn (string $file): string => file_get_contents($file),
            glob($directory.'/Lightning*.php') ?: []
        ));
    }
}
