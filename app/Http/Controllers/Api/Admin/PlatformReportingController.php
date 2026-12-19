<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Middleware\Operations\Reporting\PlatformReportingService;
use App\Models\LedgerTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformReportingController extends Controller
{
    public function overview(PlatformReportingService $reporting): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $reporting->overview()]);
    }

    public function balances(PlatformReportingService $reporting): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            'generated_at' => now()->toISOString(),
            'balances' => $reporting->ledgerBalances(),
            'basis' => 'posted_balanced_ledger_journals_only',
        ]]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'reference' => ['nullable', 'string', 'max:150'],
            'type' => ['nullable', 'string', 'max:50'],
            'asset' => ['nullable', 'string', 'max:10'],
            'network' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = LedgerTransaction::query()->with(['entries.ledgerAccount.user'])
            ->whereNotNull('posted_at')->latest('posted_at')->latest('id');

        foreach (['reference', 'type', 'asset', 'network'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $field === 'reference' ? 'like' : '=', $field === 'reference' ? '%'.$filters[$field].'%' : $filters[$field]);
            }
        }
        if (! empty($filters['user_id'])) {
            $query->whereHas('entries.ledgerAccount', fn ($q) => $q->where('user_id', $filters['user_id']));
        }
        if (! empty($filters['from'])) $query->where('posted_at', '>=', $filters['from']);
        if (! empty($filters['to'])) $query->where('posted_at', '<=', $filters['to']);

        $page = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        $page->getCollection()->transform(fn (LedgerTransaction $transaction) => $this->present($transaction));

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function show(int $ledgerTransaction): JsonResponse
    {
        $record = LedgerTransaction::query()->with(['entries.ledgerAccount.user'])
            ->whereNotNull('posted_at')->findOrFail($ledgerTransaction);

        return response()->json(['success' => true, 'data' => $this->present($record)]);
    }

    private function present(LedgerTransaction $record): array
    {
        return [
            'id' => $record->id,
            'reference' => $record->reference,
            'type' => $record->type,
            'asset' => $record->asset,
            'network' => $record->network,
            'description' => $record->description,
            'posted_at' => $record->posted_at?->toISOString(),
            'entries' => $record->entries->map(fn ($entry) => [
                'id' => $entry->id,
                'direction' => $entry->direction,
                'amount' => (int) $entry->amount_sats,
                'unit' => strtolower((string) $record->asset) === 'btc' ? 'sats' : strtolower((string) $record->asset),
                'account' => [
                    'id' => $entry->ledgerAccount?->id,
                    'code' => $entry->ledgerAccount?->code,
                    'name' => $entry->ledgerAccount?->name,
                    'type' => $entry->ledgerAccount?->account_type,
                    'user' => $entry->ledgerAccount?->user ? [
                        'uuid' => $entry->ledgerAccount->user->uuid,
                        'name' => $entry->ledgerAccount->user->name,
                    ] : null,
                ],
            ])->values(),
        ];
    }
}
