<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LedgerTransaction;
use App\Models\PayoutTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PayoutTransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'max:40'],
            'provider' => ['sometimes', 'string', 'max:40'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'currency_code' => ['sometimes', 'string', 'size:3'],
            'payout_rail' => ['sometimes', 'string', 'max:40'],
            'operator' => ['sometimes', 'string', 'max:60'],
            'reference' => ['sometimes', 'string', 'max:64'],
            'user_id' => ['sometimes', 'uuid'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        if (isset($data['from'], $data['to']) && $data['to'] < $data['from']) {
            throw ValidationException::withMessages([
                'to' => 'The to date must be on or after the from date.',
            ]);
        }

        $query = PayoutTransaction::query()
            ->with(['user:uuid,name,email', 'limitReservation'])
            ->latest('id');

        foreach (['status', 'provider', 'country_code', 'currency_code', 'payout_rail', 'operator', 'user_id'] as $field) {
            if (isset($data[$field]) && $data[$field] !== '') {
                $query->where($field, $data[$field]);
            }
        }

        if (! empty($data['reference'])) {
            $query->where('reference', 'ilike', '%' . addcslashes($data['reference'], '%_\\') . '%');
        }
        if (! empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }

        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'success' => true,
            'data' => $page->through(fn (PayoutTransaction $payout): array => $this->summary($payout)),
        ]);
    }

    public function show(int $payout): JsonResponse
    {
        $record = PayoutTransaction::query()
            ->with([
                'user:uuid,name,email',
                'wallet:id,user_id,asset,network,status',
                'limitReservation',
                'legacyMobileMoneyPayout:id,reference,status,provider,provider_reference,provider_status,submission_started_at,provider_checked_at,settled_at,ledger_posted_at,refunded_at,failure_reason',
            ])
            ->findOrFail($payout);

        $journals = collect([
            'debit' => 'btc-mobile-money:' . $record->reference,
            'refund' => 'btc-mobile-money-refund:' . $record->reference,
        ])->map(function (string $reference, string $kind): ?array {
            $journal = LedgerTransaction::query()
                ->with(['entries.ledgerAccount:id,code,name,account_type,asset,network'])
                ->where('reference', $reference)
                ->first();

            if (! $journal) {
                return null;
            }

            return [
                'kind' => $kind,
                'id' => $journal->id,
                'reference' => $journal->reference,
                'type' => $journal->type,
                'asset' => $journal->asset,
                'network' => $journal->network,
                'posted_at' => $journal->posted_at?->toISOString(),
                'entries' => $journal->entries->map(fn ($entry): array => [
                    'account' => $entry->ledgerAccount ? [
                        'code' => $entry->ledgerAccount->code,
                        'name' => $entry->ledgerAccount->name,
                        'account_type' => $entry->ledgerAccount->account_type,
                    ] : null,
                    'direction' => $entry->direction,
                    'amount_sats' => (int) $entry->amount_sats,
                ])->values(),
            ];
        })->filter()->values();

        return response()->json([
            'success' => true,
            'data' => [
                'payout' => $this->summary($record),
                'recipient' => [
                    'reference' => $record->recipient_reference,
                    'details' => $record->recipient_details,
                ],
                'funding' => [
                    'source' => $record->funding_source,
                    'status' => $record->funding_status,
                    'wallet_source' => $record->wallet_source,
                    'amount_sats' => (int) $record->amount_sats,
                    'metadata' => $record->funding_metadata,
                ],
                'quote' => [
                    'gross_amount_minor' => (int) $record->gross_amount_minor,
                    'recipient_amount_minor' => (int) $record->recipient_amount_minor,
                    'provider_fee_minor' => (int) $record->provider_fee_minor,
                    'platform_fee_minor' => (int) $record->platform_fee_minor,
                    'snapshot' => $record->quote_snapshot,
                    'rate_retrieved_at' => $record->rate_retrieved_at?->toISOString(),
                    'expires_at' => $record->quote_expires_at?->toISOString(),
                ],
                'provider' => [
                    'identifier' => $record->provider,
                    'reference' => $record->provider_reference,
                    'status' => $record->provider_status,
                    'submission_claimed_at' => $record->provider_submission_claimed_at?->toISOString(),
                    'last_checked_at' => $record->provider_checked_at?->toISOString(),
                ],
                'ledger' => [
                    'debit_posted_at' => $record->ledger_posted_at?->toISOString(),
                    'settled_at' => $record->settled_at?->toISOString(),
                    'refunded_at' => $record->refunded_at?->toISOString(),
                    'journals' => $journals,
                ],
                'reservation' => $record->limitReservation,
                'legacy_projection' => $record->legacyMobileMoneyPayout ? [
                    'id' => $record->legacyMobileMoneyPayout->id,
                    'status' => $record->legacyMobileMoneyPayout->status,
                    'provider' => $record->legacyMobileMoneyPayout->provider,
                    'provider_reference' => $record->legacyMobileMoneyPayout->provider_reference,
                    'provider_status' => $record->legacyMobileMoneyPayout->provider_status,
                    'submission_started_at' => $record->legacyMobileMoneyPayout->submission_started_at?->toISOString(),
                    'provider_checked_at' => $record->legacyMobileMoneyPayout->provider_checked_at?->toISOString(),
                    'settled_at' => $record->legacyMobileMoneyPayout->settled_at?->toISOString(),
                    'ledger_posted_at' => $record->legacyMobileMoneyPayout->ledger_posted_at?->toISOString(),
                    'refunded_at' => $record->legacyMobileMoneyPayout->refunded_at?->toISOString(),
                    'failure_reason' => $record->legacyMobileMoneyPayout->failure_reason,
                ] : null,
            ],
        ]);
    }

    private function summary(PayoutTransaction $payout): array
    {
        return [
            'id' => $payout->id,
            'reference' => $payout->reference,
            'user' => $payout->user ? [
                'uuid' => $payout->user->uuid,
                'name' => $payout->user->name,
                'email' => $payout->user->email,
            ] : null,
            'network' => $payout->network,
            'country_code' => $payout->country_code,
            'currency_code' => $payout->currency_code,
            'payout_rail' => $payout->payout_rail,
            'operator' => $payout->operator,
            'amount_sats' => (int) $payout->amount_sats,
            'gross_amount_minor' => (int) $payout->gross_amount_minor,
            'recipient_amount_minor' => (int) $payout->recipient_amount_minor,
            'provider' => $payout->provider,
            'provider_reference' => $payout->provider_reference,
            'provider_status' => $payout->provider_status,
            'status' => $payout->status,
            'funding_source' => $payout->funding_source,
            'funding_status' => $payout->funding_status,
            'reserved_at' => $payout->reserved_at?->toISOString(),
            'reservation_released_at' => $payout->reservation_released_at?->toISOString(),
            'ledger_posted_at' => $payout->ledger_posted_at?->toISOString(),
            'settled_at' => $payout->settled_at?->toISOString(),
            'refunded_at' => $payout->refunded_at?->toISOString(),
            'failure_reason' => $payout->failure_reason,
            'created_at' => $payout->created_at?->toISOString(),
            'updated_at' => $payout->updated_at?->toISOString(),
            'limit_reservation' => $payout->limitReservation ? [
                'id' => $payout->limitReservation->id,
                'status' => $payout->limitReservation->status,
                'amount_minor' => (int) $payout->limitReservation->amount_minor,
                'reserved_at' => $payout->limitReservation->reserved_at?->toISOString(),
                'consumed_at' => $payout->limitReservation->consumed_at?->toISOString(),
                'released_at' => $payout->limitReservation->released_at?->toISOString(),
            ] : null,
        ];
    }
}
