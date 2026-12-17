<?php

namespace App\Console\Commands;

use App\Models\BitcoinPayout;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Middleware\Compliance\Limits\SharedTransactionLimitService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireBitcoinPayoutAuthorizations extends Command
{
    protected $signature = 'bitcoin:payouts:expire-authorizations {--limit=100}';
    protected $description = 'Expire unapproved Bitcoin payout authorizations and release their unused limit reservations.';

    public function handle(SharedTransactionLimitService $limits, ActivityLogger $activity): int
    {
        $limit = max(1, min((int) $this->option('limit'), 500));
        $candidates = BitcoinPayout::query()
            ->whereIn('status', [BitcoinPayout::STATUS_PENDING_2FA, BitcoinPayout::STATUS_COMPLIANCE_REVIEW])
            ->where(function ($query): void {
                $query->whereNull('challenge_expires_at')->orWhere('challenge_expires_at', '<=', now());
            })
            ->orderBy('id')->limit($limit)->get(['id', 'user_id']);

        $expired = 0;
        foreach ($candidates as $candidate) {
            $reference = DB::transaction(function () use ($candidate): ?string {
                $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
                if (! $user) return null;
                $payout = BitcoinPayout::query()->where('user_id', $user->getKey())
                    ->whereKey($candidate->getKey())->lockForUpdate()->first();
                if (! $payout || ! in_array($payout->status, [BitcoinPayout::STATUS_PENDING_2FA, BitcoinPayout::STATUS_COMPLIANCE_REVIEW], true)
                    || ! $payout->challenge_expires_at || $payout->challenge_expires_at->isFuture()) return null;
                $payout->forceFill([
                    'status' => BitcoinPayout::STATUS_EXPIRED,
                    'failure_reason' => 'The authorization challenge expired before the payout was authorized.',
                ])->save();
                \App\Models\PayoutRiskAssessment::query()->where('bitcoin_payout_id', $payout->getKey())
                    ->where('status', \App\Models\PayoutRiskAssessment::STATUS_PENDING)
                    ->update(['status' => \App\Models\PayoutRiskAssessment::STATUS_EXPIRED, 'decision' => 'expired', 'review_reason' => 'Authorization expired before compliance review was completed.', 'updated_at' => now()]);
                return $payout->reference;
            }, 3);

            if ($reference !== null) {
                $limits->release('btc_layer1_send', $reference, 'Authorization challenge expired before execution.');
                $activity->log('bitcoin.payout_authorization_expired', $candidate->user,
                    'A Bitcoin payout authorization expired before execution.', ['payout_reference' => $reference]);
                $expired++;
            }
        }

        $this->info("Expired {$expired} pending Bitcoin payout authorization(s).");
        return self::SUCCESS;
    }
}
