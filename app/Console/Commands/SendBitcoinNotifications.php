<?php
namespace App\Console\Commands;

use App\Models\BitcoinNotificationEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendBitcoinNotifications extends Command
{
    protected $signature = 'bitcoin:notifications:send {--limit=50}';
    protected $description = 'Deliver pending Bitcoin email notifications from the transactional outbox';

    public function handle(): int
    {
        $limit = max(1, min(200, (int)$this->option('limit')));
        $processed = 0;

        while ($processed < $limit) {
            $event = $this->claimNextEvent();
            if (! $event) break;
            $processed++;

            try {
                $user = $event->user;
                if (! $user || ! $user->email || ! $user->email_verified_at) {
                    $event->forceFill([
                        'status'=>'skipped',
                        'locked_until'=>null,
                        'last_error'=>'Recipient has no verified email address.',
                    ])->save();
                    continue;
                }

                [$subject, $heading, $intro] = $this->copyFor($event->event_type);
                $payload = $event->payload ?? [];

                Mail::send('emails.bitcoin-event', [
                    'heading'=>$heading,
                    'intro'=>$intro,
                    'payload'=>$payload,
                    'formatBtc'=>fn($sats)=>number_format(((int)$sats)/100000000, 8, '.', ''),
                    'explorerUrl'=>!empty($payload['txid'])
                        ? 'https://www.blockchain.com/explorer/transactions/btc/'.rawurlencode($payload['txid'])
                        : null,
                ], function ($message) use ($user, $subject) {
                    $message->to($user->email)->subject($subject);
                });

                $event->forceFill(['status'=>'sent','sent_at'=>now(),'locked_until'=>null,'last_error'=>null])->save();
            } catch (Throwable $exception) {
                report($exception);
                $attempts = (int)$event->attempts;
                $delays = [1,2,5,10,20,30,60,120,240,360];
                $event->forceFill([
                    'status'=>$attempts >= 10 ? 'failed' : 'pending',
                    'available_at'=>now()->addMinutes($delays[min(max($attempts-1,0),9)]),
                    'locked_until'=>null,
                    'last_error'=>mb_substr($exception->getMessage(),0,1500),
                ])->save();
            }
        }

        $this->info("Processed {$processed} Bitcoin notification event(s).");
        return self::SUCCESS;
    }

    private function claimNextEvent(): ?BitcoinNotificationEvent
    {
        return DB::transaction(function () {
            $event = BitcoinNotificationEvent::query()
                ->where(function ($q) {
                    $q->where(function ($pending) {
                        $pending->where('status','pending')->where('available_at','<=',now());
                    })->orWhere(function ($expired) {
                        $expired->where('status','processing')->where('locked_until','<=',now());
                    });
                })
                ->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->first();

            if (! $event) return null;

            $event->forceFill([
                'status'=>'processing',
                'attempts'=>(int)$event->attempts+1,
                'locked_until'=>now()->addMinutes(5),
            ])->save();

            return $event->fresh();
        }, 3);
    }

    private function copyFor(string $type): array
    {
        return match ($type) {
            'deposit_credited'=>['Your Bitcoin deposit has been credited','Bitcoin deposit credited','Your Bitcoin deposit has been confirmed and credited to your AFRIK account.'],
            'payout_broadcast'=>['Your Bitcoin payout has been broadcast','Bitcoin payout broadcast','Your Bitcoin payout has been submitted to the Bitcoin network.'],
            'payout_confirmed'=>['Your Bitcoin payout is confirmed','Bitcoin payout confirmed','Your Bitcoin payout has reached the required confirmation threshold.'],
            'payout_failed'=>['Your Bitcoin payout could not be completed','Bitcoin payout failed','Your payout could not be completed before broadcast. Please contact support if you need assistance.'],
            'mobile_money_funding_received'=>['Bitcoin payment received','Your Bitcoin payment is confirmed','AFRIK has confirmed and credited the exact Bitcoin amount to your ledger. AFRIK is now processing your Mobile Money payout. We will send another update when its outcome is confirmed.'],
            'mobile_money_funding_mismatch'=>['Bitcoin payment amount mismatch','Your Bitcoin payment needs attention','The confirmed Bitcoin amount did not exactly match your quote. No Mobile Money payout was submitted. The confirmed Bitcoin deposit has been credited to your internal AFRIK BTC wallet. Please review the expected and received amounts below and contact support if needed.'],
            'mobile_money_funding_late'=>['Bitcoin payment arrived after expiry','Your late Bitcoin payment was credited','Your confirmed Bitcoin payment arrived after the payment window expired. It has been credited to your internal AFRIK BTC wallet. No Mobile Money payout was submitted.'],
            'mobile_money_funding_review'=>['Bitcoin payment requires review','Your Bitcoin payment needs reconciliation','Your confirmed Bitcoin deposit has been credited, but AFRIK could not safely continue the Mobile Money payout. No provider withdrawal was submitted. Please contact support with the transfer reference below.'],
            'mobile_money_provider_unknown'=>['Your Mobile Money payout needs confirmation','Mobile Money payout under review','Your exact Bitcoin payment has been credited, but AFRIK could not confirm whether the assigned payout provider accepted the Mobile Money payout. Your BTC reservation remains in place. AFRIK will not submit a duplicate payout; support may need to reconcile the provider reference.'],
            'mobile_money_payout_settled'=>['Your Mobile Money payout is complete','Mobile Money payout completed','The assigned payout provider confirmed that your Mobile Money payout was successful. AFRIK has completed the corresponding BTC ledger settlement.'],
            'mobile_money_payout_failed'=>['Your Mobile Money payout failed','Mobile Money payout unsuccessful','The assigned payout provider confirmed that the Mobile Money payout failed. The BTC reservation has been released back to your available balance.'],
            default=>throw new \RuntimeException('Unsupported Bitcoin notification event type.'),
        };
    }
}
