# CamPay environment verification diagnostics

The environment verification endpoint keeps its public error response generic. On failure it now writes a safe Laravel warning containing only:

- provider identifier
- environment name
- failure category (`http_error`, `connection_error`, `invalid_endpoint`, `credentials_missing`, or `provider_test_error`)
- exception class
- HTTP status when the provider returned an HTTP error

It deliberately does not log exception messages, request headers, response bodies, credentials, access tokens, webhook keys, or URLs. A successful test is still required before enabling the provider.

After installing, clear and rebuild Laravel caches, click **Test Production connection** once, then inspect:

```bash
grep -n -A8 -B2 'Payout provider environment verification failed' storage/logs/laravel.log | tail -n 40
```

Interpretation:

- `http_error` with 401/403: provider rejected authentication or account access.
- `http_error` with 404: configured API base URL or endpoint path is not correct for the account/environment.
- `http_error` with 5xx: provider-side failure.
- `connection_error`: DNS, TLS, firewall, timeout, or network reachability issue.
- `credentials_missing`: required credentials are not available to the runtime configuration.
- `invalid_endpoint`: configured endpoint is not HTTPS.

Do not share credentials or paste `.env` values into support messages.
