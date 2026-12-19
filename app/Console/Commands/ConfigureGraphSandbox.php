<?php

namespace App\Console\Commands;

use App\Models\PayoutProviderEnvironment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Securely configure Graph sandbox credentials without shell arguments or .env secrets. */
final class ConfigureGraphSandbox extends Command
{
    protected $signature = 'afrik:graph:configure-sandbox';

    protected $description = 'Interactively save encrypted Graph sandbox credentials and activate the sandbox environment.';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This command requires an interactive terminal so secrets are never passed as command-line arguments.');
            return self::INVALID;
        }

        $this->info('Configure Graph sandbox in AFRIK. Credentials are stored encrypted in the database.');
        $this->comment('Use Graph sandbox credentials only. Do not enter production credentials here.');

        $apiKey = trim((string) $this->secret('Graph sandbox API key'));
        $signingSecret = trim((string) $this->secret('Graph sandbox signing secret'));
        $sourceAccountId = trim((string) $this->ask('Graph sandbox source account ID'));

        if ($apiKey === '' || $signingSecret === '' || $sourceAccountId === '') {
            $this->error('Configuration cancelled. API key, signing secret and source account ID are all required.');
            return self::INVALID;
        }

        if (! $this->confirm('Save these credentials as the active Graph sandbox environment?', false)) {
            $this->warn('No changes were made.');
            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($apiKey, $signingSecret, $sourceAccountId): void {
                PayoutProviderEnvironment::query()
                    ->where('provider_identifier', 'graph')
                    ->update(['active' => false]);

                $record = PayoutProviderEnvironment::query()->firstOrNew([
                    'provider_identifier' => 'graph',
                    'environment' => 'sandbox',
                ]);

                $settings = is_array($record->settings) ? $record->settings : [];
                $settings = array_merge($settings, [
                    'api_key' => $apiKey,
                    'signing_secret' => $signingSecret,
                    'signing_mode' => 'optional',
                    'source_account_id' => $sourceAccountId,
                    'source_type' => 'wallet_account',
                ]);

                $record->fill([
                    'enabled' => true,
                    'active' => true,
                    'base_url' => 'https://api.useoval.com',
                    'settings' => $settings,
                    'changed_by' => null,
                    'change_reason' => 'Graph sandbox configured using the secure interactive Artisan command.',
                ]);
                $record->save();
            });
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Graph sandbox configuration could not be saved. Check the AFRIK application log.');
            return self::FAILURE;
        }

        $this->info('Graph sandbox configuration saved and activated.');
        $this->line('Provider: graph');
        $this->line('Environment: sandbox');
        $this->line('Enabled: yes');
        $this->line('Active: yes');
        $this->line('Secrets: encrypted and never displayed');
        $this->newLine();
        $this->comment('Next run: php artisan afrik:graph:sandbox-verify');

        return self::SUCCESS;
    }
}
