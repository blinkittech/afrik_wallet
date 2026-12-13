<?php

namespace App\Services\Bitcoin;

use App\Models\BitcoinNotificationEvent;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use App\Models\BtcMobileMoneyPayout;
use App\Models\LedgerAccount;
use App\Models\LightningPayment;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Services\Activity\ActivityLogger;
use App\Services\Fiat\IntegerMoney;
use App\Services\Security\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Handles one-time Bitcoin-address funding for BTC-to-Mobile-Money payouts.
 * The scanner calls processConfirmedDeposit only after the deposit ledger
 * credit transaction has committed.
 */
class BtcMobileMoneyExternalFundingService
{
    public function __construct(
        private readonly BitcoinRpcClient $bitcoin,
        private readonly TwoFactorService $twoFactor,
        private readonly BitcoinUserBalanceService $userBalance,
        private readonly BtcMobileMoneyPayoutDispatchService $dispatch,
        private readonly BtcMobileMoneySettlementService $settlement,
        private readonly ActivityLogger $activityLogger,
    ) {}

    public function authorize(User $user, int $payoutId, string $code, ?Request $request = null): BtcMobileMoneyPayout
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Services\Providers\FiatPayoutProviderRegistry::defaultEnabled()) {
            throw ValidationException::withMessages(['code' => 'BTC to Mobile Money payouts are currently disabled.']);
        }

        return DB::transaction(function () use ($user, $payoutId, $code, $request) {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $payout = BtcMobileMoneyPayout::query()
                ->where('user_id', $lockedUser->getKey())->whereKey($payoutId)
                ->lockForUpdate()->firstOrFail();

            $compliance = app(\App\Middleware\Compliance\Policies\CustomerKycEligibilityService::class)
                ->assertEligible($lockedUser, $payout);
            if (($compliance['risk_status'] ?? null) === 'pending_review') {
                return $payout->fresh();
            }

            if ($payout->wallet_source !== 'onchain' || $payout->funding_source !== 'external'
                || $payout->status !== BtcMobileMoneyPayout::STATUS_PENDING_2FA) {
                throw ValidationException::withMessages(['code' => 'This external funding request is no longer awaiting authorization.']);
            }
            if (! $payout->quote_expires_at || $payout->quote_expires_at->isPast()
                || ! $payout->challenge_expires_at || $payout->challenge_expires_at->isPast()) {
                throw ValidationException::withMessages(['code' => 'This quote has expired. Please request a new quote.']);
            }
            if ($payout->challenge_attempts >= 5) {
                throw ValidationException::withMessages(['code' => 'Too many attempts. Please request a new quote.']);
            }
            if (! $lockedUser->hasTwoFactorEnabled() || ! $lockedUser->two_factor_secret) {
                throw ValidationException::withMessages(['code' => 'Google Authenticator must be enabled to authorize this transfer.']);
            }

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            if (! $wallet || (string) $wallet->user_id !== (string) $lockedUser->getKey()
                || $wallet->asset !== 'BTC' || $wallet->network !== $payout->network
                || $wallet->status !== 'active' || $payout->network !== config('bitcoin.network')) {
                throw ValidationException::withMessages(['code' => 'The Bitcoin wallet for this transfer is not valid.']);
            }

            $timeStep = $this->twoFactor->verifyCodeAndGetTimeStep($lockedUser->two_factor_secret, $code);
            if ($timeStep === null) {
                throw ValidationException::withMessages(['code' => 'The authenticator code is invalid.']);
            }
            if ($lockedUser->two_factor_last_used_at_step !== null
                && $timeStep <= (int) $lockedUser->two_factor_last_used_at_step) {
                throw ValidationException::withMessages(['code' => 'This authenticator code has already been used. Wait for a new code.']);
            }

            $blockchain = $this->bitcoin->getBlockchainInfo();
            if (($blockchain['chain'] ?? null) !== $payout->network) {
                throw new RuntimeException('Bitcoin Core network does not match the payout network.');
            }

            // A new address is generated for this payout only. Never reuse the
            // user's general deposit address or another payout's address.
            $label = 'afrik-mm-' . $payout->reference;
            $address = $this->bitcoin->call('getnewaddress', [$label, 'bech32'], true);
            if (! is_string($address) || $address === '') {
                throw new RuntimeException('Bitcoin Core did not return a payment address.');
            }
            $addressInfo = $this->bitcoin->call('getaddressinfo', [$address], true);
            if (empty($addressInfo['ismine']) || ($addressInfo['address'] ?? null) !== $address) {
                throw new RuntimeException('Generated payment address failed wallet ownership verification.');
            }

            $paymentAddress = $wallet->addresses()->create([
                'address' => $address,
                'network' => $payout->network,
                'address_type' => 'bech32',
                'label' => $label,
                'script_pub_key' => $addressInfo['scriptPubKey'] ?? null,
                'status' => 'active',
                'is_used' => false,
            ]);

            $now = now();
            $paymentTtl = max(300, min(7200, (int) config('services.btc_mobile_money.external_payment_ttl_seconds', 1800)));
            $lockedUser->forceFill(['two_factor_last_used_at_step' => $timeStep])->save();
            $payout->forceFill([
                'status' => BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
                'funding_status' => 'awaiting_payment',
                'payment_wallet_address_id' => $paymentAddress->id,
                'payment_expires_at' => $now->copy()->addSeconds($paymentTtl),
                'authorized_totp_time_step' => $timeStep,
                'authorized_at' => $now,
                'reserved_at' => null,
                'reservation_released_at' => null,
                'submission_started_at' => null,
            ])->save();

            $this->activityLogger->log('bitcoin.mobile_money.external_payment_address_created', $lockedUser,
                'A unique Bitcoin payment address was created for a BTC to Mobile Money payout.', [
                    'transfer_reference' => $payout->reference,
                    'wallet_source' => $payout->wallet_source,
                    'funding_source' => $payout->funding_source,
                    'wallet_address_id' => $paymentAddress->id,
                    'network' => $payout->network,
                    'expected_amount_sats' => (int) $payout->amount_sats,
                    'expires_at' => $payout->payment_expires_at?->toIso8601String(),
                ], $request);

            return $payout->fresh(['paymentAddress']);
        }, 3);
    }

    /**
     * Process a confirmed transaction after its outputs have been credited.
     * Exactly one output to the unique address must match the quote. Any
     * mismatch stays in the user's wallet ledger and never triggers CamPay.
     */
    public function processConfirmedDeposit(BitcoinTransaction $deposit): void
    {
        if (! config('services.btc_mobile_money.enabled') || ! \App\Services\Providers\FiatPayoutProviderRegistry::defaultEnabled()) {
            return;
        }

        $requiredConfirmations = max(5, (int) config('services.btc_mobile_money.external_onchain_confirmations', 5));
        if ($deposit->credited_at === null || $deposit->status !== 'credited'
            || (int) $deposit->confirmations < $requiredConfirmations) {
            return;
        }

        $deposit->loadMissing('walletAddress');
        $paymentAddress = $deposit->walletAddress;
        if (! $paymentAddress) {
            return;
        }

        $candidatePayout = BtcMobileMoneyPayout::query()
            ->where('payment_wallet_address_id', $paymentAddress->id)
            ->where('wallet_source', 'onchain')->where('funding_source', 'external')
            ->first();

        if (! $candidatePayout || ! in_array($candidatePayout->status, [
            BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT,
            BtcMobileMoneyPayout::STATUS_EXPIRED,
        ], true)) {
            return;
        }

        /*
         * Inspect the complete wallet transaction, not just the vout that
         * happened to trigger this callback. A user must pay this unique
         * address with exactly one output, and that output must equal the
         * quote in satoshis. This prevents a split/multi-output transaction
         * from triggering CamPay merely because one vout matches.
         */
        $walletTransaction = $this->bitcoin->call(
            'gettransaction',
            [$deposit->txid, true],
            true
        );

        if (! is_array($walletTransaction)) {
            throw new RuntimeException('Bitcoin Core returned an invalid payment transaction response.');
        }

        $outputsByVout = [];
        foreach (($walletTransaction['details'] ?? []) as $detail) {
            if (($detail['category'] ?? null) !== 'receive'
                || ($detail['address'] ?? null) !== $paymentAddress->address
                || ! is_numeric($detail['vout'] ?? null)) {
                continue;
            }

            $vout = (int) $detail['vout'];
            $outputsByVout[$vout] = $this->btcAmountToSatoshis($detail['amount'] ?? null);
        }

        if (! array_key_exists((int) $deposit->vout, $outputsByVout) || $outputsByVout === []) {
            return;
        }

        /*
         * Do not evaluate the payout until every output to this payment
         * address in the transaction has been independently detected,
         * confirmed and credited to the user's ledger. The scanner calls
         * this method after each output, so a multi-output transaction will
         * be evaluated when its final output has been credited.
         */
        $creditedOutputs = BitcoinTransaction::query()
            ->where('network', $deposit->network)
            ->where('txid', $deposit->txid)
            ->where('wallet_address_id', $paymentAddress->id)
            ->whereIn('vout', array_keys($outputsByVout))
            ->get()
            ->keyBy(fn (BitcoinTransaction $row) => (int) $row->vout);

        foreach ($outputsByVout as $vout => $outputSats) {
            $output = $creditedOutputs->get((int) $vout);
            if (! $output || $output->credited_at === null || $output->status !== 'credited'
                || (int) $output->confirmations < $requiredConfirmations
                || (int) $output->amount_sats !== $outputSats) {
                return;
            }
        }

        $received = array_sum($outputsByVout);
        $outputCount = count($outputsByVout);
        $paymentDetectedAt = $creditedOutputs->pluck('detected_at')
            ->filter()->sortBy(fn ($date) => $date->getTimestamp())->first()
            ?? $deposit->detected_at;
        $paymentCreditedAt = $creditedOutputs->pluck('credited_at')
            ->filter()->sortByDesc(fn ($date) => $date->getTimestamp())->first()
            ?? $deposit->credited_at;
        $outputVouts = array_map('intval', array_keys($outputsByVout));

        $payout = DB::transaction(function () use (
            $deposit,
            $candidatePayout,
            $outputsByVout,
            $received,
            $outputCount,
            $paymentDetectedAt,
            $paymentCreditedAt,
            $outputVouts
        ) {
            $lockedDeposit = BitcoinTransaction::query()
                ->whereKey($deposit->id)->lockForUpdate()->first();
            if (! $lockedDeposit || $lockedDeposit->credited_at === null || $lockedDeposit->status !== 'credited') {
                return null;
            }

            $payout = BtcMobileMoneyPayout::query()
                ->whereKey($candidatePayout->id)
                ->where('payment_wallet_address_id', $lockedDeposit->wallet_address_id)
                ->lockForUpdate()->first();

            if (! $payout || $payout->wallet_source !== 'onchain' || $payout->funding_source !== 'external'
                || (int) $lockedDeposit->wallet_id !== (int) $payout->wallet_id
                || (string) $lockedDeposit->user_id !== (string) $payout->user_id
                || $lockedDeposit->network !== $payout->network
                || ! in_array($payout->status, [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED], true)) {
                return null;
            }

            // Recheck the credited rows while holding locks before making the
            // exact-amount decision or reserving funds for CamPay.
            $lockedOutputs = BitcoinTransaction::query()
                ->where('network', $lockedDeposit->network)
                ->where('txid', $lockedDeposit->txid)
                ->where('wallet_address_id', $lockedDeposit->wallet_address_id)
                ->whereIn('vout', array_keys($outputsByVout))
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (BitcoinTransaction $row) => (int) $row->vout);

            foreach ($outputsByVout as $vout => $outputSats) {
                $output = $lockedOutputs->get((int) $vout);
                if (! $output || $output->credited_at === null || $output->status !== 'credited'
                    || (int) $output->confirmations < max(5, (int) config('services.btc_mobile_money.external_onchain_confirmations', 5))
                    || (int) $output->amount_sats !== $outputSats) {
                    return null;
                }
            }

            $expected = (int) $payout->amount_sats;
            $common = [
                // One transaction row is retained as the immutable primary
                // link; received_amount_sats records the total to this address.
                'payment_bitcoin_transaction_id' => $lockedDeposit->id,
                'received_amount_sats' => $received,
                'payment_credited_at' => $paymentCreditedAt,
            ];

            if ($outputCount !== 1 || $received !== $expected) {
                $reason = $outputCount !== 1
                    ? 'The Bitcoin payment used multiple outputs to the AFRIK payment address. One exact output is required.'
                    : ($received < $expected
                        ? 'Confirmed Bitcoin payment was below the exact quoted amount.'
                        : 'Confirmed Bitcoin payment exceeded the exact quoted amount.');

                $payout->forceFill($common + [
                    'status' => BtcMobileMoneyPayout::STATUS_AMOUNT_MISMATCH,
                    'funding_status' => 'amount_mismatch',
                    'funding_failure_reason' => $reason,
                    'failure_reason' => 'The confirmed Bitcoin payment did not meet the exact single-output requirement. No Mobile Money payout was submitted; confirmed funds remain credited to the internal BTC wallet.',
                ])->save();

                $this->notify($payout, 'mobile_money_funding_mismatch', [
                    'reference' => $payout->reference,
                    'expected_amount_sats' => $expected,
                    'received_amount_sats' => $received,
                    'output_count' => $outputCount,
                    'output_vouts' => $outputVouts,
                    'txid' => $lockedDeposit->txid,
                ]);

                $this->activityLogger->log('bitcoin.mobile_money.external_amount_mismatch', $payout->user,
                    'Confirmed external Bitcoin payment did not meet the exact single-output quote; CamPay was not called.', [
                        'transfer_reference' => $payout->reference,
                        'expected_amount_sats' => $expected,
                        'received_amount_sats' => $received,
                        'output_count' => $outputCount,
                        'output_vouts' => $outputVouts,
                        'txid' => $lockedDeposit->txid,
                    ]);

                return null;
            }

            $detectedBeforeExpiry = $payout->payment_expires_at
                && $paymentDetectedAt
                && $paymentDetectedAt->lte($payout->payment_expires_at);

            if (! $detectedBeforeExpiry) {
                $payout->forceFill($common + [
                    'status' => BtcMobileMoneyPayout::STATUS_EXPIRED,
                    'funding_status' => 'late_payment',
                    'funding_failure_reason' => 'The exact Bitcoin amount arrived after the payment window expired.',
                    'failure_reason' => 'The Bitcoin payment arrived after expiry. It has been credited to the internal BTC wallet; no Mobile Money payout was submitted.',
                ])->save();

                $this->notify($payout, 'mobile_money_funding_late', [
                    'reference' => $payout->reference,
                    'expected_amount_sats' => $expected,
                    'received_amount_sats' => $received,
                    'txid' => $lockedDeposit->txid,
                ]);

                return null;
            }

            $wallet = Wallet::query()->whereKey($payout->wallet_id)->lockForUpdate()->first();
            $accountCode = sprintf('BTC:USER:%s:%s', $payout->user_id, $payout->network);
            $account = LedgerAccount::query()->where('code', $accountCode)
                ->where('user_id', $payout->user_id)->where('wallet_id', $payout->wallet_id)
                ->where('account_type', 'liability')->where('asset', 'BTC')
                ->where('network', $payout->network)->where('status', 'active')
                ->lockForUpdate()->first();

            if (! $wallet || $wallet->status !== 'active' || ! $account) {
                $payout->forceFill($common + [
                    'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'funding_status' => 'ledger_account_review',
                    'funding_failure_reason' => 'The user BTC ledger account could not be safely reserved.',
                ])->save();
                $this->notify($payout, 'mobile_money_funding_review', [
                    'reference' => $payout->reference,
                    'expected_amount_sats' => $expected,
                    'received_amount_sats' => $received,
                    'txid' => $lockedDeposit->txid,
                ]);
                return null;
            }

            $posted = $this->userBalance->getPostedBalanceForAccount($account);
            $bitcoinReserved = (int) BitcoinPayout::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $fiatReserved = (int) BtcMobileMoneyPayout::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->whereKeyNot($payout->id)->reservingBalance()->sum('amount_sats');
            $lightningReserved = (int) \App\Models\LightningPayment::query()
                ->where('user_id', $payout->user_id)->where('network', $payout->network)
                ->reservingBalance()->sum('total_debit_sats');
            $available = max(0, $posted - $bitcoinReserved - $fiatReserved - $lightningReserved);

            if ($expected > $available) {
                $payout->forceFill($common + [
                    'status' => BtcMobileMoneyPayout::STATUS_FUNDING_REVIEW,
                    'funding_status' => 'insufficient_available_balance',
                    'funding_failure_reason' => 'The credited amount is exact, but the available user balance could not be reserved safely.',
                ])->save();
                $this->notify($payout, 'mobile_money_funding_review', [
                    'reference' => $payout->reference,
                    'expected_amount_sats' => $expected,
                    'received_amount_sats' => $received,
                    'txid' => $lockedDeposit->txid,
                ]);
                return null;
            }

            // Durable gate: only after this transaction commits can CamPay run.
            $payout->forceFill($common + [
                'status' => BtcMobileMoneyPayout::STATUS_PROCESSING,
                'funding_status' => 'exact_amount_credited',
                'reserved_at' => now(),
                'reservation_released_at' => null,
                            ])->save();

            // The verified external deposit is already credited to the user
            // liability. Debit it now, before any CamPay request can be queued.
            $this->settlement->debitForDispatch($payout->fresh());

            $this->notify($payout, 'mobile_money_funding_received', [
                'reference' => $payout->reference,
                'expected_amount_sats' => $expected,
                'received_amount_sats' => $received,
                'txid' => $lockedDeposit->txid,
                'vout' => (int) $lockedDeposit->vout,
            ]);

            $this->activityLogger->log('bitcoin.mobile_money.external_payment_credited', $payout->user,
                'Exact Bitcoin amount was verified and debited from the user ledger before CamPay dispatch.', [
                    'transfer_reference' => $payout->reference,
                    'amount_sats' => $expected,
                    'txid' => $lockedDeposit->txid,
                    'vout' => (int) $lockedDeposit->vout,
                    'output_count' => $outputCount,
                    'available_before_debit_sats' => $available,
                ]);

            return $payout->fresh();
        }, 3);

        if ($payout) {
            // Funding and BTC debit are committed before this provider call.
            // Dispatch immediately so the payout status is updated in the
            // same lifecycle, without waiting for a queue worker.
            $this->dispatch->dispatch((int) $payout->id);
        }
    }

    /** Normalize a Bitcoin Core BTC amount to the exact satoshi precision. */
    private function btcAmountToSatoshis(mixed $amount): int
    {
        if (! is_numeric($amount)) {
            throw new RuntimeException('Bitcoin Core returned an invalid output amount.');
        }

        // Bitcoin Core's wallet RPC reports at most 8 decimal places. Normalize
        // its JSON numeric value to that precision before integer conversion.
        $decimal = number_format((float) $amount, 8, '.', '');
        return IntegerMoney::btcToSats($decimal);
    }

    /** Recovery sweep: find confirmed/credited outputs whose scanner callback was interrupted. */
    public function reconcileFundedPayments(int $limit = 50): int
    {
        // Expire unpaid intents, but retain their one-time address mapping so
        // any later confirmed deposit can still be credited and identified as late.
        $expiredIds = BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'onchain')->where('funding_source', 'external')
            ->where('status', BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT)
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<', now())
            ->pluck('id');

        if ($expiredIds->isNotEmpty()) {
            BtcMobileMoneyPayout::query()->whereIn('id', $expiredIds)->update([
                'status' => BtcMobileMoneyPayout::STATUS_EXPIRED,
                'funding_status' => 'expired_unpaid',
                'funding_failure_reason' => 'No payment was detected before the payment window expired.',
                'updated_at' => now(),
            ]);
            foreach ($expiredIds as $expiredId) {
                $expiredPayout = BtcMobileMoneyPayout::query()->find($expiredId);
                if ($expiredPayout) {
                    app(\App\Middleware\Compliance\Limits\PayoutLimitReservationService::class)
                        ->release($expiredPayout, 'External on-chain funding window expired without payment.');
                }
            }
        }

        $deposits = BitcoinTransaction::query()
            ->whereNotNull('credited_at')
            ->where('status', 'credited')
            ->where('confirmations', '>=', max(5, (int) config('services.btc_mobile_money.external_onchain_confirmations', 5)))
            ->whereHas('walletAddress', fn ($q) => $q->whereHas('wallet', fn ($w) => $w->where('asset', 'BTC')))
            ->whereIn('wallet_address_id', BtcMobileMoneyPayout::query()
                ->select('payment_wallet_address_id')->where('wallet_source', 'onchain')->where('funding_source', 'external')
                ->whereIn('status', [BtcMobileMoneyPayout::STATUS_AWAITING_PAYMENT, BtcMobileMoneyPayout::STATUS_EXPIRED]))
            ->orderBy('id')->limit(max(1, min(200, $limit)))->get();

        foreach ($deposits as $deposit) {
            $this->processConfirmedDeposit($deposit);
        }

        // A process can die after reserving the balance but before recording a
        // provider reference. Never resubmit such a payout automatically.
        BtcMobileMoneyPayout::query()
            ->where('wallet_source', 'onchain')->where('funding_source', 'external')
            ->where('status', BtcMobileMoneyPayout::STATUS_PROCESSING)
            ->whereNull('provider_reference')
            ->whereNotNull('submission_started_at')
            ->where('submission_started_at', '<=', now()->subMinutes(5))
            ->limit(max(1, min(200, $limit)))
            ->get()->each(function (BtcMobileMoneyPayout $payout) {
                $payout->forceFill([
                    'status' => BtcMobileMoneyPayout::STATUS_PROVIDER_UNKNOWN,
                    'failure_reason' => 'No provider feedback was received within five minutes. The payout is timed out for user visibility, but the BTC debit remains reserved until CamPay confirms the outcome. AFRIK will not submit it again.',
                ])->save();
                $this->notify($payout, 'mobile_money_provider_unknown', ['reference' => $payout->reference, 'amount_sats' => (int) $payout->amount_sats]);
                $this->activityLogger->log('bitcoin.mobile_money.external_submission_unknown', $payout->user,
                    'External-funding CamPay submission has no recorded provider reference; duplicate submission blocked.',
                    ['transfer_reference' => $payout->reference]);
            });

        return $deposits->count();
    }

    /** Submit a verified external Lightning payout through the shared dispatcher. */
    public function submitVerifiedLightningPayout(BtcMobileMoneyPayout $payout): void
    {
        $fresh = BtcMobileMoneyPayout::query()->whereKey($payout->id)->firstOrFail();
        if ($fresh->wallet_source !== 'lightning' || $fresh->funding_source !== 'external'
            || $fresh->status !== BtcMobileMoneyPayout::STATUS_PROCESSING
            || ! $fresh->reserved_at || ! $fresh->ledger_posted_at
            || ! $fresh->lightning_settled_at || ! $fresh->lightning_payment_hash
            || (int) $fresh->received_amount_sats !== (int) $fresh->amount_sats) {
            throw new RuntimeException('Lightning payout has not passed funding verification and ledger debit.');
        }
        // The Lightning invoice settlement and BTC ledger debit are already
        // committed. Submit to CamPay immediately through the shared
        // at-most-once dispatcher.
        $this->dispatch->dispatch((int) $fresh->id);
    }

    private function notify(BtcMobileMoneyPayout $payout, string $type, array $payload): void
    {
        BitcoinNotificationEvent::query()->firstOrCreate(
            ['event_key' => 'btc-mobile-money:' . $type . ':' . $payout->id],
            [
                'event_type' => $type,
                'user_id' => $payout->user_id,
                'subject_type' => BtcMobileMoneyPayout::class,
                'subject_id' => (string) $payout->id,
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ]
        );
    }

}
