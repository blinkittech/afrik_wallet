# AFRIK Wallet Core complete rewrite manifest

This directory is the working copy of the complete rewritten source. It is intended to replace the previous application source tree as a whole. It is not an installable patch.

## Identity and schema

- The existing `User` Eloquent model is the only application identity model.
- `users.id` is a UUID primary key.
- Existing user-reference column names such as `user_id`, `reviewed_by`, `uploaded_by`, `blocked_by`, `suspended_by`, and `live_reviewed_by` are retained and use UUID types.
- Existing table names are retained. No authentication, token, challenge, or alternate identity tables are added.
- The Lightning payments table includes an idempotency-key column for user API invoice/payment preparation.

## Application surface

- Laravel API routes only. `bootstrap/app.php` does not register browser routes.
- No Blade controllers, view resources, frontend assets, Vite configuration, or npm package manifest.
- User bearer-token authentication is separate from Developer API key authentication.
- Email verification, profile completion, TOTP enrollment/challenge, recovery codes, password reset/change, token revocation, and user activity history are API endpoints.
- Wallet API endpoints reuse the existing Bitcoin, Lightning, Mobile Money, ledger, payout, and reconciliation services.
- Developer Mode activation, key management, webhook management, and live-access applications use the authenticated User API.
- Administrator user inspection, activity review, compliance approval, document review, and IP-block management use authenticated administrator API endpoints.
- Initial administrator capability is granted only through the controlled `afrik:admin:grant` CLI command.

## Financial and security controls

- Financial execution remains behind the existing provider/configuration gates.
- Bitcoin payout authorization uses a fresh, replay-protected TOTP and balance reservation.
- Lightning outgoing payments reserve amount plus fee limit before LND submission.
- User API Lightning invoice creation claims its idempotency key before the external LND request. Uncertain results remain unresolved and must not be retried with a new key.
- Bitcoin payout and Mobile Money quote retries enforce idempotency-key payload consistency.
- Compliance documents use private storage and authenticated owner/administrator downloads.
- Live Developer API keys and live webhook endpoints remain unavailable until explicit administrator compliance approval.

## Test coverage added or adapted

- User authentication, onboarding, email verification, TOTP, recovery codes, password management, and token lifecycle.
- User UUID schema and UUID foreign-key column types.
- API-only Developer Mode, API-key creation/rotation/revocation, compliance applications, and webhook management.
- Administrator API access, compliance review, document decisions, and IP-block operations.
- Existing Bitcoin, Lightning, Mobile Money, ledger, Developer API, webhook, and regression tests remain in the source tree and have been adapted to UUID user references and the API-only architecture where required.

See [Build validation](BUILD_VALIDATION.md) for the exact checks performed and the environment limitations.
