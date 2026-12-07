<?php

namespace App\Console\Commands;

use App\Models\DeveloperAccount;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use Illuminate\Console\Command;

class ActivateDeveloperAccount extends Command
{
    protected $signature = 'afrik:developer:activate
        {user_id : UUID of the existing user account}';

    protected $description = 'Activate sandbox Developer Mode for an existing user account.';

    public function handle(ActivityLogger $activityLogger): int
    {
        $user = User::query()->find($this->argument('user_id'));

        if (! $user) {
            $this->error('The specified user does not exist.');
            return self::FAILURE;
        }

        $account = DeveloperAccount::query()
            ->where('user_id', $user->getKey())
            ->first();

        if ($account?->isSuspended()) {
            $this->error('This Developer Mode account is suspended and cannot be reactivated from the command line.');
            return self::FAILURE;
        }

        if ($account) {
            $this->info('Developer Mode is already active or has already been initialized.');
            return self::SUCCESS;
        }

        $account = DeveloperAccount::query()->create([
            'user_id' => $user->getKey(),
            'status' => DeveloperAccount::STATUS_ACTIVE,
            'activated_at' => now(),
            'live_access_status' => DeveloperAccount::LIVE_NOT_REQUESTED,
        ]);

        $activityLogger->log(
            'developer.account.activated',
            $user,
            'Sandbox Developer Mode activated through the command line.',
            [
                'developer_account_id' => $account->id,
                'live_access_status' => $account->live_access_status,
                'activated_via' => 'artisan',
            ]
        );

        $this->info('Sandbox Developer Mode activated. This does not grant live API access.');

        return self::SUCCESS;
    }
}
