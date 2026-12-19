# Configure Graph sandbox credentials

N9NE does not need a provider-credential endpoint for this temporary setup. Graph is configured in AFRIK's payout middleware, where provider environments are stored in the encrypted `payout_provider_environments.settings` column.

Run this from the AFRIK application directory using an interactive terminal:

```bash
php artisan afrik:graph:configure-sandbox
```

The command prompts for the Graph sandbox API key, signing secret, and source account ID. The two secrets are hidden while typing. Values are not accepted as command-line options, printed, or written to `.env`. The command asks for confirmation, then saves and activates the `graph` / `sandbox` environment. Laravel's encrypted model cast protects the settings at rest.

After configuration:

```bash
php artisan afrik:graph:sandbox-verify
```

This only checks sandbox bank discovery. Account resolution can then be checked with real Graph sandbox test details:

```bash
php artisan afrik:graph:sandbox-verify --account=0123456789 --bank-code=YOUR_GRAPH_SANDBOX_BANK_CODE
```

Do not submit a sandbox payout until bank discovery and account resolution have succeeded. A sandbox payout requires the separate explicit confirmation flag documented in `GRAPH_SANDBOX_VERIFICATION.md`.

The command only configures sandbox. It does not change production credentials or enable the Graph provider for customer payouts in the provider catalogue. The existing global payout controls and provider enablement remain authoritative.
