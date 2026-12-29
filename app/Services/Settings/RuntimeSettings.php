<?php

namespace App\Services\Settings;

use App\Models\RuntimeSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

class RuntimeSettings
{
    /**
     * Only business policy values are runtime-editable. Infrastructure,
     * credentials, network identity and execution kill-switches are not.
     */
    public static function definitions(): array
    {
        return [
            'bitcoin.deposit_confirmations' => ['type' => 'integer', 'min' => 1, 'max' => 100, 'group' => 'bitcoin_deposits', 'description' => 'Bitcoin confirmations required before a deposit is credited.'],
            'services.bitcoin_collections.fee_bps' => ['type' => 'integer', 'min' => 0, 'max' => 5000, 'group' => 'bitcoin_collections', 'description' => 'Shared Bitcoin collection fee in basis points, added on top of the requested amount for personal collections, payment links and WooCommerce.'],
            'bitcoin.pending_alert_minutes' => ['type' => 'integer', 'min' => 5, 'max' => 10080, 'group' => 'bitcoin_deposits', 'description' => 'Age in minutes before a pending deposit is flagged for operations.'],
            'bitcoin.payouts.max_fee_sats' => ['type' => 'integer', 'min' => 1, 'max' => 1000000, 'group' => 'bitcoin_payouts', 'description' => 'Maximum permitted Bitcoin Layer 1 payout fee in satoshis.'],
            'bitcoin.payouts.min_confirmations' => ['type' => 'integer', 'min' => 1, 'max' => 100, 'group' => 'bitcoin_payouts', 'description' => 'Minimum confirmations required by the Bitcoin payout execution policy.'],
            'bitcoin.lightning.invoice_expiry_seconds' => ['type' => 'integer', 'min' => 60, 'max' => 86400, 'group' => 'lightning', 'description' => 'Default Lightning invoice expiry in seconds.'],
            'bitcoin.lightning.max_invoice_sats' => ['type' => 'integer', 'min' => 1, 'max' => 100000000, 'group' => 'lightning', 'description' => 'Maximum Lightning invoice amount in satoshis.'],
            'bitcoin.lightning.max_payment_fee_sats' => ['type' => 'integer', 'min' => 1, 'max' => 100000, 'group' => 'lightning', 'description' => 'Maximum Lightning payment fee in satoshis.'],
            'bitcoin.lightning.max_payment_sats' => ['type' => 'integer', 'min' => 1, 'max' => 100000000, 'group' => 'lightning', 'description' => 'Maximum Lightning payment amount in satoshis.'],
            'bitcoin.lightning.payment_timeout_seconds' => ['type' => 'integer', 'min' => 5, 'max' => 600, 'group' => 'lightning', 'description' => 'Lightning payment request timeout in seconds.'],
            'services.usd_xaf.rate_milli' => ['type' => 'integer', 'min' => 1, 'max' => 1000000000, 'group' => 'fiat_exchange_rates', 'description' => 'Admin-managed XAF per USD exchange rate, stored in thousandths. Example: 600000 means 600.000 XAF per USD.'],
            'services.btc_mobile_money.quote_ttl_seconds' => ['type' => 'integer', 'min' => 30, 'max' => 1800, 'group' => 'btc_fiat_payouts', 'description' => 'BTC-to-local-fiat payout quote validity in seconds.'],
            'services.btc_mobile_money.external_payment_ttl_seconds' => ['type' => 'integer', 'min' => 60, 'max' => 86400, 'group' => 'btc_fiat_payouts', 'description' => 'Expiry window for externally funded payout instructions in seconds.'],
            'services.btc_mobile_money.external_onchain_confirmations' => ['type' => 'integer', 'min' => 5, 'max' => 100, 'group' => 'btc_fiat_payouts', 'description' => 'Bitcoin confirmations required before an externally funded fiat payout can proceed.'],
            'services.btc_mobile_money.max_amount_sats' => ['type' => 'integer', 'min' => 1, 'max' => 100000000, 'group' => 'btc_fiat_payouts', 'description' => 'Maximum BTC amount allowed for a fiat payout.'],
            'services.btc_mobile_money.provider_fee_bps' => ['type' => 'integer', 'min' => 0, 'max' => 5000, 'group' => 'btc_fiat_payouts', 'description' => 'Configured provider fee in basis points.'],
            'services.btc_mobile_money.platform_fee_bps' => ['type' => 'integer', 'min' => 0, 'max' => 5000, 'group' => 'btc_fiat_payouts', 'description' => 'Configured platform fee in basis points.'],
            'services.btc_mobile_money.min_payout_xaf' => ['type' => 'integer', 'min' => 1, 'max' => 100000000, 'group' => 'btc_fiat_payouts', 'description' => 'Minimum XAF payout amount. This setting applies only to the existing Cameroon corridor.'],
            'customer_kyc.risk.manual_review_thresholds.CM.XAF' => ['type' => 'integer', 'min' => 1, 'max' => 100000000000, 'group' => 'compliance_risk', 'description' => 'Cameroon XAF payout amount at which a manual compliance review is required, in minor currency units.'],
            'customer_kyc.risk.manual_review_thresholds.CM.SAT' => ['type' => 'integer', 'min' => 1, 'max' => 2100000000000000, 'group' => 'compliance_risk', 'description' => 'Cameroon Bitcoin Layer 1 or Lightning send amount at which manual review is required, in satoshis.'],
            'customer_kyc.risk.velocity_limits.CM.XAF.max_transactions_per_hour' => ['type' => 'integer', 'min' => 1, 'max' => 1000, 'group' => 'compliance_risk', 'description' => 'Maximum hourly Cameroon local-fiat payout count before manual review.'],
            'customer_kyc.risk.velocity_limits.CM.XAF.max_amount_per_hour' => ['type' => 'integer', 'min' => 1, 'max' => 100000000000, 'group' => 'compliance_risk', 'description' => 'Maximum hourly Cameroon local-fiat payout amount before manual review, in XAF minor units.'],
            'customer_kyc.risk.velocity_limits.CM.SAT.max_transactions_per_hour' => ['type' => 'integer', 'min' => 1, 'max' => 1000, 'group' => 'compliance_risk', 'description' => 'Maximum hourly outgoing Bitcoin/Lightning transaction count before manual review.'],
            'customer_kyc.risk.velocity_limits.CM.SAT.max_amount_per_hour' => ['type' => 'integer', 'min' => 1, 'max' => 2100000000000000, 'group' => 'compliance_risk', 'description' => 'Maximum hourly outgoing Bitcoin/Lightning amount before manual review, in satoshis.'],
        ];
    }

    public function apply(): void
    {
        try {
            $overrides = RuntimeSetting::query()->get()->keyBy('key');
            foreach ($overrides as $key => $setting) {
                $value = $setting->value;
                $definition = self::definitions()[$key] ?? null;
                if ($definition !== null
                    && is_array($value)
                    && array_key_exists('value', $value)
                    && is_int($value['value'])
                    && $value['value'] >= $definition['min']
                    && $value['value'] <= $definition['max']) {
                    config([$key => $value['value']]);
                }
            }
        } catch (\Throwable) {
            // The application must still boot before migrations or during a DB outage.
        }
    }

    public function currentValues(): array
    {
        $definitions = self::definitions();
        $stored = RuntimeSetting::query()->get()->keyBy('key');
        $result = [];
        foreach ($definitions as $key => $definition) {
            $storedValue = $stored->get($key)?->value;
            $fallback = config($key);
            $rawValue = is_array($storedValue) && array_key_exists('value', $storedValue)
                ? $storedValue['value']
                : $fallback;
            Arr::set($result, $key, [
                'value' => $this->normalizeValue($key, $rawValue),
                'source' => $stored->has($key) ? 'database' : 'deployment_config',
                'type' => $definition['type'],
                'min' => $definition['min'],
                'max' => $definition['max'],
                'group' => $definition['group'],
                'description' => $definition['description'],
                'updated_at' => $stored->get($key)?->updated_at?->toIso8601String(),
                'change_reason' => $stored->get($key)?->change_reason,
            ]);
        }
        return $result;
    }

    public function update(array $values, string $reason, string $actorId): array
    {
        $definitions = self::definitions();
        return DB::transaction(function () use ($values, $reason, $actorId, $definitions): array {
            $existing = RuntimeSetting::query()
                ->whereIn('key', array_keys($values))
                ->lockForUpdate()
                ->get()
                ->keyBy('key');

            $records = [];
            $before = [];
            $after = [];
            foreach ($values as $key => $value) {
                if (! isset($definitions[$key])) {
                    continue;
                }
                $stored = $existing->get($key);
                $beforeValue = is_array($stored?->value) && array_key_exists('value', $stored->value)
                    ? $stored->value['value']
                    : config($key);
                $before[$key] = $this->normalizeValue($key, $beforeValue);
                $value = $this->normalizeValue($key, $value);

                $record = RuntimeSetting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => ['value' => $value], 'changed_by' => $actorId, 'change_reason' => $reason]
                );
                $records[$key] = $record;
                $after[$key] = $value;
            }

            return ['records' => $records, 'before' => $before, 'after' => $after];
        }, 3);
    }

    /** Keep API values and audit snapshots consistent with their declared types. */
    private function normalizeValue(string $key, mixed $value): mixed
    {
        $definition = self::definitions()[$key] ?? null;

        if (($definition['type'] ?? null) === 'integer' && is_numeric($value)) {
            return (int) $value;
        }

        return $value;
    }
}
