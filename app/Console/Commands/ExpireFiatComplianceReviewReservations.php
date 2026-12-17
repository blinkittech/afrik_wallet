<?php

namespace App\Console\Commands;

use App\Middleware\Compliance\Limits\SharedTransactionLimitService;
use App\Models\BtcMobileMoneyPayout;
use App\Models\PayoutRiskAssessment;
use App\Models\PayoutTransaction;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExpireFiatComplianceReviewReservations extends Command
{
    protected $signature = 'compliance:expire-fiat-review-reservations {--limit=100}';
    protected $description = 'Expire fiat payout compliance reviews whose quote or authorization challenge has expired and release their allowance.';

    public function handle(SharedTransactionLimitService $limits, ActivityLogger $activity): int
    {
        $limit = max(1, min((int) $this->option('limit'), 500));
        $processed = 0;

        foreach ([PayoutTransaction::class, BtcMobileMoneyPayout::class] as $model) {
            $query = $model::query()->where('status', $model::STATUS_COMPLIANCE_REVIEW)
                ->where(function ($q): void {
                    $q->whereNull('challenge_expires_at')
                        ->orWhere('challenge_expires_at', '<=', now())
                        ->orWhereNull('quote_expires_at')
                        ->orWhere('quote_expires_at', '<=', now());
                })->orderBy('id')->limit($limit);

            foreach ($query->get() as $candidate) {
                $reference = DB::transaction(function () use ($model, $candidate): ?string {
                    $user = User::query()->whereKey($candidate->user_id)->lockForUpdate()->first();
                    if (! $user) return null;
                    $record = $model::query()->whereKey($candidate->getKey())->lockForUpdate()->first();
                    if (! $record || $record->status !== $model::STATUS_COMPLIANCE_REVIEW
                        || (($record->challenge_expires_at?->isFuture() ?? false) && ($record->quote_expires_at?->isFuture() ?? false))) {
                        return null;
                    }
                    $record->forceFill([
                        'status' => $model::STATUS_EXPIRED,
                        'failure_reason' => 'Payout quote or authorization challenge expired during compliance review.',
                    ])->save();
                    PayoutRiskAssessment::query()->where($model === PayoutTransaction::class ? 'payout_transaction_id' : 'payout_id', $record->getKey())
                        ->where('status', PayoutRiskAssessment::STATUS_PENDING)
                        ->update(['status' => PayoutRiskAssessment::STATUS_EXPIRED, 'decision' => 'expired', 'review_reason' => 'Payout quote or authorization challenge expired before review was completed.', 'updated_at' => now()]);
                    return $record->reference;
                }, 3);

                if ($reference !== null) {
                    try {
                        $limits->release('btc_fiat_payout', $reference, 'Payout quote or authorization challenge expired during compliance review.');
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                    $activity->log('compliance.risk.review_expired', $candidate->user,
                        'A fiat payout compliance review expired before an administrator decision.', [
                            'transaction_reference' => $reference,
                            'transaction_type' => 'btc_fiat_payout',
                            'subject_type' => $model,
                            'subject_id' => $candidate->getKey(),
                        ]);
                    $processed++;
                }
            }
        }

        $this->info("Expired {$processed} fiat payout compliance review reservation(s).");
        return self::SUCCESS;
    }
}
