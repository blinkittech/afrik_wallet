# AFRIK Phase C2: canonical lifecycle synchronization

## Included changes

- Adds `LegacyPayoutCanonicalSynchronizer` to mirror mutable lifecycle and funding state from the current legacy payout into its linked `PayoutTransaction`.
- Adds `BtcMobileMoneyPayoutObserver` and registers it in `AppServiceProvider` so Eloquent saves synchronize an existing canonical row.
- Synchronizes the provider submission timeout bulk-update path explicitly because query-builder updates bypass Eloquent observers.
- Does not create missing canonical rows. Dispatch remains fail-closed when the canonical record is absent.
- Rejects a conflicting provider assignment rather than overwriting the immutable canonical provider.
- Adds feature coverage for provider claim, provider response, settlement state synchronization and missing-row behavior.

## Apply

Copy the included files into the matching paths in the AFRIK project, replacing the existing `AppServiceProvider.php`, `PayoutExecutionOrchestrator.php`, and `BtcMobileMoneyDebitAndIdempotencyTest.php` with these versions. These files are based on the supplied 2026-12-14 source archive and include the Phase C1 canonical fixture and rail-capability test changes found in that archive.

Do not apply older overlapping versions of these files after this patch.

## Verification required

Run only against `afrik_wallet_test`:

```bash
php artisan test --filter=BtcMobileMoneyDebitAndIdempotencyTest
php artisan test --filter=PayoutCorridorResolverTest
php artisan test
```

No migration is included or required. Do not run real payouts or production database operations for this patch.

## Known scope boundary

This is a compatibility synchronization stage, not the final canonical execution cutover. Any query-builder bulk update outside the explicitly updated provider-timeout path must be reviewed and synchronized in the next C2 follow-up before claiming complete lifecycle coverage. Webhook lookup and settlement orchestration still use the legacy payout and remain scheduled for later C3/C4 work.
