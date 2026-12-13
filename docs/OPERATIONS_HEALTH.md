# Operational health and diagnostics

The administrator API exposes two read-only operational endpoints:

- `GET /api/admin/system/health` returns configuration/readiness status without probing external nodes.
- `POST /api/admin/system/diagnostics` performs read-only `getblockchaininfo` against the configured Bitcoin Core RPC and `getinfo` against the configured local LND REST endpoint.

Both routes are inside the existing user-token, account-readiness and administrator middleware group. They do not expose credentials, raw exception messages, macaroon contents, RPC URLs, or provider response bodies.

The diagnostics endpoint never calls a payout, invoice creation, payment, broadcast, withdrawal, or provider transfer method. CamPay is reported as configured or not configured. The application does not claim CamPay network reachability because no documented safe, read-only provider health endpoint is currently implemented.

## Scheduler heartbeat

The Laravel scheduler records `afrik:ops-heartbeat` every minute. The health endpoint considers a heartbeat recent for 180 seconds. Configure the operating-system scheduler to run Laravel's scheduler every minute:

```cron
* * * * * cd /path/to/afrik-wallet-core && php artisan schedule:run >> /dev/null 2>&1
```

The heartbeat confirms scheduler execution only. It does not prove queue-worker liveness.

## Queue worker supervision

The queue check reports the configured queue connection and explicitly marks worker liveness as unverified. Configure the process supervisor (for example systemd or Supervisor) to keep the Laravel queue worker running, restart it on failure, and retain worker logs. Do not treat a configured queue driver as proof that jobs are being processed.

## Production safety

The diagnostics endpoint is restricted to administrators and performs read-only checks. It does not change payout switches, provider activation, wallet balances, reservations, API keys, or credentials. It is not a substitute for controlled provider certification or a production incident runbook.
