<?php

namespace App\Middleware\Payments\Collections;

use App\Models\BitcoinCollectionSession;
use App\Models\BitcoinTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class BitcoinCollectionLifecycleService
{
    public function __construct(
        private readonly BitcoinCollectionFeeSettlementService $feeSettlement,
        private readonly \App\Services\Developer\DeveloperWebhookEventDispatcher $webhookDispatcher,
    ) {}

    public function syncForDeposit(BitcoinTransaction $deposit): void
    {
        if (! $deposit->wallet_address_id) {
            return;
        }

        $sessionId = BitcoinCollectionSession::query()
            ->where('wallet_address_id', $deposit->wallet_address_id)
            ->value('id');
        if (! $sessionId) {
            return;
        }

        DB::transaction(function () use ($sessionId): void {
            $session = BitcoinCollectionSession::query()->whereKey($sessionId)->lockForUpdate()->first();
            if (! $session) {
                return;
            }

            $deposits = BitcoinTransaction::query()
                ->where('wallet_address_id', $session->wallet_address_id)
                ->where('network', $session->network);

            $credited = (int) (clone $deposits)->where('status', 'credited')->whereNotNull('credited_at')->sum('amount_sats');
            $pending = (int) (clone $deposits)->whereIn('status', ['detected', 'confirming', 'confirmed'])->whereNull('credited_at')->sum('amount_sats');
            $hasReorg = (clone $deposits)->where('status', 'reorg_review')->exists();
            $firstDetected = (clone $deposits)->whereNotNull('detected_at')->min('detected_at');
            $session->first_payment_detected_at ??= $firstDetected;

            $expired = now()->greaterThanOrEqualTo($session->expires_at);
            if ($expired) {
                $session->expired_at ??= $session->expires_at;
            }

            $expected = (int) $session->total_amount_sats;
            $firstDetectedAfterExpiry = $firstDetected !== null
                && Carbon::parse($firstDetected)->greaterThan($session->expires_at);
            if ($hasReorg) {
                $session->status = BitcoinCollectionSession::STATUS_REVIEW_REQUIRED;
                $session->reviewed_at = null;
                $session->reviewed_by = null;
                $session->review_note = null;
                if ($credited >= $expected) {
                    $session->completed_at ??= now();
                }
            } elseif ($credited >= $expected && $session->reviewed_at !== null) {
                // Preserve an administrator's explicit approval on later
                // deposit refreshes, unless a reorganisation reopens review.
                $session->status = $credited > $expected
                    ? BitcoinCollectionSession::STATUS_OVERPAID
                    : BitcoinCollectionSession::STATUS_COMPLETED;
                $session->completed_at ??= now();
            } elseif ($credited >= $expected && $firstDetectedAfterExpiry) {
                $session->status = BitcoinCollectionSession::STATUS_REVIEW_REQUIRED;
                $session->completed_at ??= now();
            } elseif ($credited >= $expected) {
                $session->status = $credited > $expected
                    ? BitcoinCollectionSession::STATUS_OVERPAID
                    : BitcoinCollectionSession::STATUS_COMPLETED;
                $session->completed_at ??= now();
            } elseif ($pending > 0) {
                $session->status = BitcoinCollectionSession::STATUS_DETECTED;
            } elseif ($credited > 0) {
                $session->status = $firstDetectedAfterExpiry
                    ? BitcoinCollectionSession::STATUS_REVIEW_REQUIRED
                    : ($expired
                        ? BitcoinCollectionSession::STATUS_UNDERPAID
                        : BitcoinCollectionSession::STATUS_PARTIALLY_PAID);
            } elseif ($expired) {
                $session->status = BitcoinCollectionSession::STATUS_EXPIRED;
            } else {
                $session->status = BitcoinCollectionSession::STATUS_PENDING;
            }

            $session->save();

            // The fee is allocated only after the full gross amount has been
            // credited by AFRIK's existing confirmed-deposit ledger workflow.
            if ($credited >= $expected && ! $hasReorg) {
                $this->feeSettlement->settleIfComplete($session, $credited);
                $session->refresh()->load('walletAddress');

                // A late payment remains in operational review. Do not emit the
                // merchant payment.received event until it is explicitly accepted.
                if (in_array($session->status, [
                    BitcoinCollectionSession::STATUS_COMPLETED,
                    BitcoinCollectionSession::STATUS_OVERPAID,
                ], true)) {
                    $this->webhookDispatcher->dispatchCollectionReceived($session, $credited);
                }
            }
        }, 3);
    }


    public function approveLatePayment(string $uuid, User $reviewer, string $note): BitcoinCollectionSession
    {
        return DB::transaction(function () use ($uuid, $reviewer, $note): BitcoinCollectionSession {
            $session = BitcoinCollectionSession::query()
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();
            if (! $session) {
                throw new NotFoundHttpException('The Bitcoin collection session could not be found.');
            }
            if ($session->status !== BitcoinCollectionSession::STATUS_REVIEW_REQUIRED) {
                throw new ConflictHttpException('This collection session is not awaiting operational review.');
            }

            $deposits = BitcoinTransaction::query()
                ->where('wallet_address_id', $session->wallet_address_id)
                ->where('network', $session->network);
            $credited = (int) (clone $deposits)
                ->where('status', 'credited')
                ->whereNotNull('credited_at')
                ->sum('amount_sats');
            $hasReorg = (clone $deposits)->where('status', 'reorg_review')->exists();

            if ($hasReorg) {
                throw new ConflictHttpException('A Bitcoin reorganisation review is still open for this collection.');
            }
            if ($credited < (int) $session->total_amount_sats) {
                throw new ConflictHttpException('The full quoted Bitcoin amount has not been credited.');
            }

            $this->feeSettlement->settleIfComplete($session, $credited);
            $session->forceFill([
                'status' => $credited > (int) $session->total_amount_sats
                    ? BitcoinCollectionSession::STATUS_OVERPAID
                    : BitcoinCollectionSession::STATUS_COMPLETED,
                'completed_at' => $session->completed_at ?? now(),
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->getKey(),
                'review_note' => trim($note),
            ])->save();

            $session->refresh()->load('walletAddress');
            $this->webhookDispatcher->dispatchCollectionReceived($session, $credited);

            return $session;
        }, 3);
    }

    public function expireDueSessions(int $limit = 500): int
    {
        $ids = BitcoinCollectionSession::query()
            ->whereIn('status', [
                BitcoinCollectionSession::STATUS_PENDING,
                BitcoinCollectionSession::STATUS_DETECTED,
                BitcoinCollectionSession::STATUS_PARTIALLY_PAID,
            ])
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit(max(1, min(2000, $limit)))
            ->pluck('id');

        foreach ($ids as $id) {
            $session = BitcoinCollectionSession::query()->find($id);
            if ($session) {
                $deposit = BitcoinTransaction::query()
                    ->where('wallet_address_id', $session->wallet_address_id)
                    ->where('network', $session->network)
                    ->latest('id')
                    ->first();
                if ($deposit) {
                    $this->syncForDeposit($deposit);
                } else {
                    $session->forceFill([
                        'status' => BitcoinCollectionSession::STATUS_EXPIRED,
                        'expired_at' => $session->expires_at,
                    ])->save();
                }
            }
        }

        return $ids->count();
    }
}
