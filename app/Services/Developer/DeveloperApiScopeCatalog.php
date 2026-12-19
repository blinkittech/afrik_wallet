<?php

namespace App\Services\Developer;

/** Single source of truth for the scopes accepted by developer API keys. */
final class DeveloperApiScopeCatalog
{
    public static function all(): array
    {
        return [
            'wallet:read' => ['label' => 'Read wallet', 'description' => 'Read the wallet and balance associated with the API key.'],
            'wallet:receive' => ['label' => 'Receive funds', 'description' => 'Create or access supported Bitcoin receiving addresses.'],
            'deposits:read' => ['label' => 'Read deposits', 'description' => 'Read deposit records and confirmation status.'],
            'transactions:read' => ['label' => 'Read transactions', 'description' => 'Read wallet transaction history.'],
            'requests:read' => ['label' => 'Read API requests', 'description' => 'Read API request history for the developer account or application.'],
            'usage:read' => ['label' => 'Read API usage', 'description' => 'Read API usage totals and request status summaries.'],
            'payment_requests:read' => ['label' => 'Read payment requests', 'description' => 'Read payment request records and status.'],
            'payment_requests:write' => ['label' => 'Manage payment requests', 'description' => 'Create and manage payment requests.'],
            'payouts:read' => ['label' => 'Read payouts', 'description' => 'Read payout records and payout status.'],
            'payouts:write' => ['label' => 'Create payouts', 'description' => 'Prepare supported Bitcoin payouts.'],
            'lightning:read' => ['label' => 'Read Lightning payments', 'description' => 'Read Lightning invoices and payment status.'],
            'lightning:receive' => ['label' => 'Receive Lightning', 'description' => 'Create Lightning invoices.'],
            'lightning:pay' => ['label' => 'Send Lightning', 'description' => 'Prepare and authorize supported Lightning payments.'],
            'mobile_money:quote' => ['label' => 'Quote Mobile Money payouts', 'description' => 'Request supported BTC-to-local-fiat payout quotes.'],
            'mobile_money:read' => ['label' => 'Read Mobile Money payouts', 'description' => 'Read Mobile Money payout records and status.'],
            'mobile_money:authorize' => ['label' => 'Authorize Mobile Money payouts', 'description' => 'Authorize eligible Mobile Money payouts under existing compliance and security controls.'],
            'local_payouts:read' => ['label' => 'Read local-fiat payouts', 'description' => 'Read enabled provider-neutral payout corridors and local-fiat payout status for this application.'],
            'local_payouts:quote' => ['label' => 'Create local-fiat payout quotes', 'description' => 'Create provider-neutral local-fiat payout quotes for enabled corridors.'],
            'local_payouts:authorize' => ['label' => 'Authorize local-fiat payouts', 'description' => 'Authorize eligible local-fiat payouts using the account second factor and existing compliance controls.'],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
