<?php

namespace App\Console\Commands;

use App\Middleware\Providers\Adapters\Graph\GraphApiClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/** Explicit, sandbox-pinned Graph connectivity and controlled payout verification. */
final class VerifyGraphSandbox extends Command
{
    protected $signature = 'afrik:graph:sandbox-verify
        {--account= : Nigerian 10-digit beneficiary account number}
        {--bank-code= : Graph/NIP bank code}
        {--payout-id= : Fetch an existing sandbox payout by its Graph payout ID, without submitting another payout}
        {--submit-payout : Create a real provider-side sandbox payout after successful account resolution}
        {--amount-kobo= : Positive NGN amount in kobo, required with --submit-payout}
        {--confirm-sandbox-payout= : Must equal SUBMIT-SANDBOX-PAYOUT to authorize sandbox submission}
        {--description=AFRIK sandbox verification : Provider payout description}';

    protected $description = 'Verify Graph sandbox bank discovery, account resolution, and optionally submit an explicitly authorized sandbox payout.';

    public function handle(GraphApiClient $graph): int
    {
        try {
            // Every call is explicitly pinned to sandbox, regardless of the active environment.
            $this->info('Checking Graph sandbox credentials and bank directory...');
            $banksResponse = $graph->banks('sandbox');
            $banks = $banksResponse['data'] ?? $banksResponse['banks'] ?? $banksResponse;
            if (! is_array($banks) || count($banks) < 1) {
                $this->error('Graph sandbox responded, but no bank records were returned.');
                return self::FAILURE;
            }
            $this->info('Graph sandbox authentication: OK');
            $this->info('Bank directory: '.count($banks).' record(s) returned.');

            $account = trim((string) $this->option('account'));
            $bankCode = trim((string) $this->option('bank-code'));
            $submit = (bool) $this->option('submit-payout');
            $payoutId = trim((string) $this->option('payout-id'));
            if ($payoutId !== '') {
                if ($account !== '' || $bankCode !== '' || $submit) {
                    $this->error('--payout-id cannot be combined with account resolution or payout submission options.');
                    return self::INVALID;
                }
                $existing = $graph->payout($payoutId, 'sandbox');
                $existingData = (array) ($existing['data'] ?? $existing);
                $status = $this->findScalarByKeys($existingData, ['status', 'payout_status', 'transaction_status']) ?? 'unknown';
                $amount = $this->findScalarByKeys($existingData, ['amount', 'payout_amount']);
                $currency = $this->findScalarByKeys($existingData, ['currency']) ?? 'NGN';
                $customReference = $this->findScalarByKeys($existingData, ['custom_reference', 'external_reference']);
                $charge = $this->findScalarByKeys($existingData, ['charge_amount', 'fee_amount', 'transaction_fee', 'charge', 'fee']);
                $this->info('Existing Graph sandbox payout lookup: OK');
                $this->line('Graph payout ID: '.$payoutId);
                $this->line('Provider status: '.$status);
                $this->line('Payout amount (minor units): '.($amount ?? 'not returned'));
                $this->line('Currency: '.$currency);
                if ($customReference !== null) $this->line('AFRIK custom reference: '.$customReference);
                if ($charge !== null) $this->line('Reported charge/fee (minor units): '.$charge);
                $this->comment('Existing payout lookup complete. No payout was submitted.');
                return self::SUCCESS;
            }
            if ($account === '' && $bankCode === '' && ! $submit) {
                $this->comment('Bank-directory check complete. Supply --account and --bank-code to verify beneficiary resolution, or --payout-id to fetch an existing sandbox payout.');
                return self::SUCCESS;
            }
            if (! preg_match('/^\d{10}$/', $account) || $bankCode === '') {
                $this->error('Account verification requires --account with exactly 10 digits and a non-empty --bank-code.');
                return self::INVALID;
            }

            $resolvedResponse = $graph->resolveAccount($account, $bankCode, 'sandbox');
            $resolved = (array) ($resolvedResponse['data'] ?? $resolvedResponse);
            $beneficiary = trim((string) ($resolved['account_name'] ?? $resolved['beneficiary_name'] ?? $resolved['name'] ?? ''));
            if ($beneficiary === '') {
                $this->error('Graph did not return a confirmed beneficiary name. No destination or payout was created.');
                return self::FAILURE;
            }
            $this->info('Account resolution: OK');
            $this->info('Beneficiary name: '.$beneficiary);
            $this->info('Account number: ********'.substr($account, -2));

            if (! $submit) {
                $this->comment('Sandbox bank discovery and account resolution completed. No payout was submitted.');
                return self::SUCCESS;
            }

            $amount = filter_var($this->option('amount-kobo'), FILTER_VALIDATE_INT);
            if (! is_int($amount) || $amount < 1) {
                $this->error('--submit-payout requires --amount-kobo as a positive integer.');
                return self::INVALID;
            }
            if ($this->option('confirm-sandbox-payout') !== 'SUBMIT-SANDBOX-PAYOUT') {
                $this->error('Payout not submitted. Pass --confirm-sandbox-payout=SUBMIT-SANDBOX-PAYOUT to explicitly authorize a sandbox transfer.');
                return self::INVALID;
            }

            $destinationResponse = $graph->createDestination([
                'account_number' => $account,
                'bank_code' => $bankCode,
                'beneficiary_name' => $beneficiary,
                'account_type' => 'personal',
            ], 'AFRIK sandbox verification '.$beneficiary, 'sandbox');
            $destination = (array) ($destinationResponse['data'] ?? $destinationResponse);
            $destinationId = trim((string) ($destination['id'] ?? $destination['destination_id'] ?? ''));
            if ($destinationId === '') {
                $this->error('Graph did not return a destination ID. No payout was submitted.');
                return self::FAILURE;
            }

            $reference = 'AFRIK-SBX-'.Str::upper(Str::random(18));
            $payoutResponse = $graph->createPayout(
                $destinationId,
                $amount,
                (string) $this->option('description'),
                $reference,
                'sandbox',
            );
            $payout = (array) ($payoutResponse['data'] ?? $payoutResponse);
            // Graph responses may wrap the payout under transaction/payout/result.
            // Search known identifier keys recursively instead of assuming data.id.
            $payoutId = $this->findScalarByKeys($payoutResponse, [
                'transaction_id', 'payout_id', 'id', 'reference', 'custom_reference',
            ]);
            $providerStatus = $this->findScalarByKeys($payoutResponse, [
                'status', 'payout_status', 'transaction_status',
            ]) ?? 'unknown';
            if ($payoutId === null || $payoutId === '') {
                $this->error('Graph returned a payout response but no recognized transaction identifier. The request may have been accepted. Inspect the Graph dashboard before retrying.');
                $this->line('AFRIK test reference: '.$reference);
                return self::FAILURE;
            }
            $this->info('Sandbox payout submitted.');
            $this->line('Graph transaction reference: '.$payoutId);
            $this->line('AFRIK test reference: '.$reference);
            $this->line('Provider status: '.(string) $providerStatus);
            $this->comment('This diagnostic payout is not an AFRIK customer payout and does not post to the AFRIK ledger. Reconcile it in Graph sandbox.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Graph sandbox verification failed. Check the AFRIK application log for the sanitized provider error.');
            return self::FAILURE;
        }
    }

    /** Find a scalar value under any known key, including nested Graph response objects. */
    private function findScalarByKeys(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && is_scalar($payload[$key])) {
                $value = trim((string) $payload[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        foreach ($payload as $value) {
            if (is_array($value)) {
                $found = $this->findScalarByKeys($value, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
