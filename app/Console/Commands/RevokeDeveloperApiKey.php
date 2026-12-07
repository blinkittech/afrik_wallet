<?php

namespace App\Console\Commands;

use App\Models\DeveloperApiKey;
use App\Services\Activity\ActivityLogger;
use Illuminate\Console\Command;

class RevokeDeveloperApiKey extends Command
{
    protected $signature = 'afrik:developer-key:revoke
        {api_key_id : ID of the API key to revoke}
        {--force : Revoke without an interactive confirmation prompt}';

    protected $description = 'Revoke a developer API key without deleting its audit history.';

    public function handle(ActivityLogger $activityLogger): int
    {
        $key = DeveloperApiKey::query()->find($this->argument('api_key_id'));

        if (! $key) {
            $this->error('The specified API key does not exist.');
            return self::FAILURE;
        }

        if ($key->revoked_at !== null) {
            $this->info('This API key has already been revoked.');
            return self::SUCCESS;
        }

        $this->warn('You are about to revoke API key '.$key->id.' ('.$key->key_prefix.').');

        if (! $this->option('force') && ! $this->confirm('Continue with revocation?')) {
            $this->comment('No changes were made.');
            return self::SUCCESS;
        }

        $key->forceFill(['revoked_at' => now()])->save();

        $activityLogger->log(
            'developer.api_key.revoked',
            $key->user,
            'Developer API key revoked through the command line.',
            [
                'api_key_id' => $key->id,
                'key_prefix' => $key->key_prefix,
                'network' => $key->network,
                'revoked_via' => 'artisan',
            ]
        );

        $this->info('API key revoked. Its audit record has been retained.');

        return self::SUCCESS;
    }
}
