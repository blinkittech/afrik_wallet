<?php

namespace App\Middleware\Contracts\Nodes;

/** Middleware-owned contract for the configured LND node. */
interface LightningNode
{
    public function getInfo(): array;

    public function getWalletBalance(): array;

    public function getChannelBalance(): array;

    public function listChannels(): array;

    public function getPendingChannels(): array;

    public function createInvoice(int $amountSats, string $memo, int $expirySeconds): array;

    /** Create an invoice with a caller-supplied 32-byte preimage for safe recovery. */
    public function createInvoiceWithPreimage(int $amountSats, string $memo, int $expirySeconds, string $preimage): array;

    public function lookupInvoice(string $paymentHashHex): array;

    public function cancelInvoice(string $paymentHashHex): array;

    public function decodePaymentRequest(string $paymentRequest): array;

    /** Estimate the lower-bound route fee for a fixed-amount BOLT11 payment request. */
    public function estimatePaymentFee(string $paymentRequest, int $timeoutSeconds = 15): array;

    public function sendPayment(string $paymentRequest, int $feeLimitSats, int $timeoutSeconds = 30): array;

    public function trackPayment(string $paymentHashHex): array;
}
