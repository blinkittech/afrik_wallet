<?php

namespace App\Middleware\Providers\Adapters\Lnd;

use App\Middleware\Contracts\Nodes\LightningNode;
use App\Services\Lightning\LndRestClient;

/** Explicit Middleware adapter for the configured local LND REST gateway. */
class LndNodeAdapter implements LightningNode
{
    public function __construct(private readonly LndRestClient $lnd)
    {
    }

    /** Run a callback against an explicitly selected network profile. */
    public function withNetwork(string $network, callable $callback): mixed
    {
        return $this->lnd->withNetwork($network, $callback);
    }

    public function getInfo(): array { return $this->lnd->getInfo(); }
    public function getWalletBalance(): array { return $this->lnd->getWalletBalance(); }
    public function getChannelBalance(): array { return $this->lnd->getChannelBalance(); }
    public function listChannels(): array { return $this->lnd->listChannels(); }
    public function getPendingChannels(): array { return $this->lnd->getPendingChannels(); }
    public function createInvoice(int $amountSats, string $memo, int $expirySeconds): array { return $this->lnd->createInvoice($amountSats, $memo, $expirySeconds); }
    public function createInvoiceWithPreimage(int $amountSats, string $memo, int $expirySeconds, string $preimage): array { return $this->lnd->createInvoiceWithPreimage($amountSats, $memo, $expirySeconds, $preimage); }
    public function lookupInvoice(string $paymentHashHex): array { return $this->lnd->lookupInvoice($paymentHashHex); }
    public function cancelInvoice(string $paymentHashHex): array { return $this->lnd->cancelInvoice($paymentHashHex); }
    public function decodePaymentRequest(string $paymentRequest): array { return $this->lnd->decodePaymentRequest($paymentRequest); }
    public function estimatePaymentFee(string $paymentRequest, int $timeoutSeconds = 15): array { return $this->lnd->estimatePaymentFee($paymentRequest, $timeoutSeconds); }
    public function sendPayment(string $paymentRequest, int $feeLimitSats, int $timeoutSeconds = 30): array { return $this->lnd->sendPayment($paymentRequest, $feeLimitSats, $timeoutSeconds); }
    public function trackPayment(string $paymentHashHex): array { return $this->lnd->trackPayment($paymentHashHex); }
}
