<?php
namespace App\Observers;

use App\Models\BitcoinNotificationEvent;
use App\Models\BitcoinPayout;
use App\Models\BitcoinTransaction;
use Illuminate\Database\Eloquent\Model;

class BitcoinNotificationObserver
{
    public function updated(Model $model): void
    {
        if (! $model->wasChanged('status')) return;

        $oldStatus = $model->getOriginal('status');
        $newStatus = $model->status;

        if ($model instanceof BitcoinTransaction) {
            if ($oldStatus !== 'credited' && $newStatus === 'credited') {
                $model->loadMissing(['user', 'walletAddress']);
                // External Mobile Money payment addresses use a dedicated
                // notification event after the payout funding decision.
                if (str_starts_with((string) ($model->walletAddress?->label ?? ''), 'afrik-mm-')) {
                    return;
                }
                $this->record(
                    'deposit_credited',
                    'bitcoin-deposit-credited:' . $model->getKey(),
                    $model->user_id,
                    $model,
                    [
                        'network'=>(string)$model->network,
                        'txid'=>(string)$model->txid,
                        'vout'=>(int)$model->vout,
                        'amount_sats'=>(int)$model->amount_sats,
                        'confirmations'=>(int)$model->confirmations,
                        'credited_at'=>$model->credited_at?->toIso8601String(),
                    ]
                );
            }
            return;
        }

        if (! $model instanceof BitcoinPayout) return;

        $type = match (true) {
            $oldStatus !== BitcoinPayout::STATUS_BROADCAST && $newStatus === BitcoinPayout::STATUS_BROADCAST => 'payout_broadcast',
            $oldStatus !== BitcoinPayout::STATUS_CONFIRMED && $newStatus === BitcoinPayout::STATUS_CONFIRMED => 'payout_confirmed',
            $oldStatus !== BitcoinPayout::STATUS_FAILED && $newStatus === BitcoinPayout::STATUS_FAILED => 'payout_failed',
            default => null,
        };

        if ($type === null) return;

        $this->record($type, 'bitcoin-'.$type.':'.$model->getKey(), $model->user_id, $model, [
            'network'=>(string)$model->network,
            'reference'=>(string)$model->reference,
            'txid'=>$model->txid,
            'recipient_address'=>(string)$model->recipient_address,
            'amount_sats'=>(int)$model->amount_sats,
            'fee_sats'=>(int)$model->fee_sats,
            'total_debit_sats'=>(int)$model->total_debit_sats,
            'confirmations'=>(int)$model->confirmations,
            'broadcast_at'=>$model->broadcast_at?->toIso8601String(),
            'confirmed_at'=>$model->confirmed_at?->toIso8601String(),
        ]);
    }

    private function record(string $type, string $key, int|string $userId, Model $subject, array $payload): void
    {
        BitcoinNotificationEvent::query()->firstOrCreate(
            ['event_key'=>$key],
            [
                'event_type'=>$type,
                'user_id'=>$userId,
                'subject_type'=>$subject::class,
                'subject_id'=>(string)$subject->getKey(),
                'payload'=>$payload,
                'status'=>'pending',
                'attempts'=>0,
                'available_at'=>now(),
            ]
        );
    }
}
