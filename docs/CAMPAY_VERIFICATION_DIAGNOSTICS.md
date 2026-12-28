# CamPay environment verification diagnostics

The administrator environment-test endpoint keeps its public error message generic. On failure it writes a safe Laravel warning containing only the provider identifier, environment, failure category, exception class, and HTTP status. It never logs exception messages, request headers, response bodies, credentials, access tokens, webhook keys, or full URLs.

The API error response also includes a safe `error.diagnostic` object with `category`, `http_status`, and `exception_class`. This is available to authenticated administrators in the failed API response and does not contain secret values.

After a failed test, inspect the latest matching log entry:

```bash
grep -n -A8 -B2 'Payout provider environment verification failed' storage/logs/laravel.log | tail -n 40
```

Interpretation:

- `http_error` with 401/403: CamPay rejected the authentication or account access.
- `http_error` with 404: the configured API base URL or endpoint path is incorrect for the account/environment.
- `http_error` with 5xx: provider-side failure.
- `connection_error`: DNS, TLS, firewall, timeout, or network reachability issue.
- `credentials_missing`: neither a token nor a complete username/password pair is available.
- `invalid_endpoint`: the configured endpoint is missing or is not HTTPS.
- `provider_test_error`: an unexpected adapter-side failure. Use the exception class and application deployment logs for further investigation.

The test endpoint verifies credentials by requesting `/balance/`. It does not submit a payout. A successful test is still required before enabling CamPay. Never share `.env` values, tokens, passwords, webhook keys, or authorization headers.
