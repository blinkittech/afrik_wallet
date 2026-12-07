<?php

namespace App\Console\Commands;

use App\Models\DeveloperAccount;
use App\Models\DeveloperApiKey;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateDeveloperApiKey extends Command
{
    private const ALLOWED_SCOPES = [
        'wallet:read',
        'wallet:receive',
        'transactions:read',
        'deposits:read',
        'requests:read',
        'usage:read',
        'payment_requests:read',
        'payment_requests:write',
        'payouts:read',
        'payouts:write',
        'lightning:read',
        'lightning:receive',
        'lightning:pay',
        'mobile_money:quote',
        'mobile_money:read',
        'mobile_money:authorize',
    ];

    protected $signature = 'afrik:developer-key:create
        {user_id : UUID of the existing user account}
        {name : Human-readable integration name}
        {scopes* : One or more permitted API scopes}
        {--expires=90 : Expiry in days, either 90 or 365}
        {--confirm-live : Explicitly acknowledge creation of a mainnet key}';

    protected $description = 'Create a developer API key and display its secret once.';

    public function handle(ActivityLogger $activityLogger): int
    {
        $user = User::query()->find($this->argument('user_id'));

        if (! $user) {
            $this->error('The specified user does not exist.');
            return self::FAILURE;
        }

        if (
            ! $user->email_verified_at
            || ! $user->hasCompletedProfile()
            || ! $user->hasTwoFactorEnabled()
        ) {
            $this->error('The user must have verified email, a completed profile, and enabled two-factor authentication.');
            return self::FAILURE;
        }

        $developerAccount = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->first();

        if (! $developerAccount || ! $developerAccount->isActive()) {
            $this->error('The user must have an active Developer Mode account.');
            return self::FAILURE;
        }

        $network = (string) config('bitcoin.network', 'testnet4');

        if ($network === 'main') {
            if (! $this->option('confirm-live')) {
                $this->error('Refusing to create a mainnet key without --confirm-live.');
                return self::FAILURE;
            }

            if (! $developerAccount->canUseLiveApi()) {
                $this->error('Mainnet API access requires explicit administrator compliance approval.');
                return self::FAILURE;
            }
        }

        $expiresInDays = (int) $this->option('expires');

        if (! in_array($expiresInDays, [90, 365], true)) {
            $this->error('The --expires option must be 90 or 365.');
            return self::FAILURE;
        }

        $scopes = array_values(array_unique(array_map(
            static fn ($scope) => trim((string) $scope),
            (array) $this->argument('scopes')
        )));

        if ($scopes === []) {
            $this->error('At least one API scope is required.');
            return self::FAILURE;
        }

        $invalidScopes = array_values(array_diff($scopes, self::ALLOWED_SCOPES));

        if ($invalidScopes !== []) {
            $this->error('Unsupported scopes: '.implode(', ', $invalidScopes));
            $this->line('Allowed scopes: '.implode(', ', self::ALLOWED_SCOPES));
            return self::FAILURE;
        }

        $environment = $network === 'main' ? 'live' : 'test';
        $identifier = bin2hex(random_bytes(8));
        $publishableKey = "afrik_{$environment}_pk_{$identifier}";
        $keyPrefix = "afrik_{$environment}_sk_{$identifier}";
        $secret = bin2hex(random_bytes(32));
        $plainTextKey = $keyPrefix.'.'.$secret;

        $apiKey = DB::transaction(function () use (
            $user,
            $network,
            $expiresInDays,
            $scopes,
            $publishableKey,
            $keyPrefix,
            $secret
        ): DeveloperApiKey {
            return DeveloperApiKey::query()->create([
                'user_id' => $user->getKey(),
                'name' => Str::limit((string) $this->argument('name'), 80, ''),
                'key_prefix' => $keyPrefix,
                'publishable_key' => $publishableKey,
                'secret_hash' => hash('sha256', $secret),
                'network' => $network,
                'scopes' => $scopes,
                'expires_at' => now()->addDays($expiresInDays),
            ]);
        });

        $activityLogger->log(
            'developer.api_key.created',
            $user,
            'Developer API credentials created through the command line.',
            [
                'api_key_id' => $apiKey->id,
                'key_prefix' => $keyPrefix,
                'publishable_key' => $publishableKey,
                'network' => $network,
                'scopes' => $scopes,
                'expires_at' => $apiKey->expires_at?->toIso8601String(),
                'created_via' => 'artisan',
            ]
        );

        $this->newLine();
        $this->info('Developer API key created. Copy the secret now. It cannot be retrieved again.');
        $this->line('Key ID: '.$apiKey->id);
        $this->line('Network: '.$network);
        $this->line('Publishable key: '.$publishableKey);
        $this->line('Secret API key: '.$plainTextKey);
        $this->line('Scopes: '.implode(', ', $scopes));
        $this->line('Expires: '.$apiKey->expires_at?->toIso8601String());
        $this->newLine();
        $this->warn('Store the secret in a secure secret manager. Never commit it or place it in frontend/mobile client code.');

        return self::SUCCESS;
    }
}
