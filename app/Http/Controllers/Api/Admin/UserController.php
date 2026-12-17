<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'verified' => ['nullable', 'in:yes,no'],
            'two_factor' => ['nullable', 'in:yes,no'],
            'admin' => ['nullable', 'in:yes,no'],
            'account_status' => ['nullable', Rule::in(['active', 'suspended', 'blocked'])],
        ]);

        $query = User::query()->with(['profile', 'adminRoles:id,slug,name'])->withCount(['wallets', 'bitcoinTransactions', 'bitcoinPayouts'])->latest('created_at');
        if (! empty($filters['q'])) {
            $term = trim($filters['q']);
            $query->where(function ($builder) use ($term): void {
                if (Str::isUuid($term)) {
                    $builder->orWhereKey($term);
                }
                $builder->orWhere('name', 'ilike', '%'.$term.'%')->orWhere('email', 'ilike', '%'.$term.'%');
            });
        }
        if (($filters['verified'] ?? null) === 'yes') {
            $query->whereNotNull('email_verified_at');
        } elseif (($filters['verified'] ?? null) === 'no') {
            $query->whereNull('email_verified_at');
        }
        if (($filters['two_factor'] ?? null) === 'yes') {
            $query->whereNotNull('two_factor_enabled_at');
        } elseif (($filters['two_factor'] ?? null) === 'no') {
            $query->whereNull('two_factor_enabled_at');
        }
        if (! empty($filters['account_status'])) {
            $query->where('account_status', $filters['account_status']);
        }
        if (($filters['admin'] ?? null) === 'yes') {
            $query->where('is_admin', true);
        } elseif (($filters['admin'] ?? null) === 'no') {
            $query->where('is_admin', false);
        }

        $users = $query->paginate(min(50, max(1, (int) $request->query('per_page', 20))))
            ->through(fn (User $user) => $this->present($user));

        return response()->json(['success' => true, 'data' => $users]);
    }

    public function show(string $user): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        $record = User::query()->withCount(['wallets', 'bitcoinTransactions', 'bitcoinPayouts'])->with([
            'profile',
            'wallets' => fn ($query) => $query->latest('id'),
            'bitcoinTransactions' => fn ($query) => $query->latest('id')->limit(10),
            'bitcoinPayouts' => fn ($query) => $query->latest('id')->limit(10),
            'developerAccount',
            'adminRoles:id,slug,name',
        ])->whereKey($user)->firstOrFail();

        $data = $this->present($record);
        $data['wallets'] = $record->wallets->map(fn ($wallet) => [
            'id' => $wallet->getKey(), 'asset' => $wallet->asset, 'network' => $wallet->network, 'status' => $wallet->status,
        ])->all();
        $data['recent_bitcoin_transactions'] = $record->bitcoinTransactions->map(fn ($transaction) => [
            'id' => $transaction->getKey(), 'txid' => $transaction->txid, 'network' => $transaction->network,
            'amount_sats' => (int) $transaction->amount_sats, 'status' => $transaction->status,
            'confirmations' => (int) $transaction->confirmations, 'created_at' => $transaction->created_at?->toIso8601String(),
        ])->all();
        $data['recent_bitcoin_payouts'] = $record->bitcoinPayouts->map(fn ($payout) => [
            'id' => $payout->getKey(), 'reference' => $payout->reference, 'network' => $payout->network,
            'amount_sats' => (int) $payout->amount_sats, 'status' => $payout->status,
            'txid' => $payout->txid, 'created_at' => $payout->created_at?->toIso8601String(),
        ])->all();
        $data['developer_account'] = $record->developerAccount ? [
            'status' => $record->developerAccount->status,
            'live_access_status' => $record->developerAccount->live_access_status,
        ] : null;

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function updateAccountStatus(Request $request, string $user, ActivityLogger $activity): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        $data = $request->validate([
            'account_status' => ['required', Rule::in(['active', 'suspended', 'blocked'])],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $record = DB::transaction(function () use ($request, $user, $data, $activity): User {
            // Serialize administrator status changes. Locking all administrator rows
            // in a stable order prevents two concurrent requests from each
            // observing the other administrator as still active.
            User::query()
                ->where('is_admin', true)
                ->orderBy('uuid')
                ->lockForUpdate()
                ->get(['uuid']);

            $target = User::query()->whereKey($user)->lockForUpdate()->firstOrFail();
            $nextStatus = $data['account_status'];
            $previousStatus = $target->account_status ?? User::ACCOUNT_ACTIVE;

            if ($target->getKey() === $request->user()->getKey() && $nextStatus !== User::ACCOUNT_ACTIVE) {
                abort(422, 'An administrator cannot suspend or block their own account.');
            }

            if ($target->isAdmin() && $nextStatus !== User::ACCOUNT_ACTIVE) {
                $activeAdministrators = User::query()
                    ->where('is_admin', true)
                    ->where('account_status', User::ACCOUNT_ACTIVE)
                    ->count();
                abort_if($activeAdministrators <= 1 && $previousStatus === User::ACCOUNT_ACTIVE, 409,
                    'The last active administrator account cannot be suspended or blocked.');
            }

            if ($previousStatus === $nextStatus) {
                return $target;
            }

            $target->forceFill([
                'account_status' => $nextStatus,
                'account_status_changed_at' => now(),
                'account_status_changed_by' => $request->user()->getKey(),
                'account_status_reason' => $data['reason'],
            ])->save();

            $activity->log('customer.account_status_changed', $request->user(),
                'A customer account operating status was changed.', [
                    'target_user_uuid' => $target->getKey(),
                    'before' => $previousStatus,
                    'after' => $nextStatus,
                    'reason' => $data['reason'],
                ], $request);

            return $target->fresh();
        }, 3);

        return response()->json(['success' => true, 'message' => 'Customer account status updated.', 'data' => $this->present($record)]);
    }

    private function adminRoleSlugs(User $user): array
    {
        if (! $user->isAdmin()) {
            return [];
        }

        if ($user->relationLoaded('adminRoles')) {
            $slugs = $user->adminRoles->pluck('slug')->values()->all();
            return $slugs !== [] ? $slugs : ['administrator'];
        }

        return $user->adminRoles()->pluck('slug')->all() ?: ['administrator'];
    }

    private function present(User $user): array
    {
        return [
            'uuid' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->profile?->phone_e164,
            'profile' => $user->profile ? [
                'country_code' => $user->profile->country_code,
                'city' => $user->profile->city,
                'address_line_1' => $user->profile->address_line_1,
                'address_line_2' => $user->profile->address_line_2,
                'postal_code' => $user->profile->postal_code,
            ] : null,
            'email_verified' => $user->hasVerifiedEmail(),
            'profile_completed' => $user->hasCompletedProfile(),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'is_admin' => $user->isAdmin(),
            'account_status' => $user->account_status ?? User::ACCOUNT_ACTIVE,
            'account_status_changed_at' => $user->account_status_changed_at?->toIso8601String(),
            'account_status_reason' => $user->account_status_reason,
            'admin_roles' => $this->adminRoleSlugs($user),
            'wallets_count' => $user->wallets_count,
            'bitcoin_transactions_count' => $user->bitcoin_transactions_count,
            'bitcoin_payouts_count' => $user->bitcoin_payouts_count,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
