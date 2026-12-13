# Customer KYC implementation patch

This patch adds a customer KYC workflow linked to the existing `users.uuid` identity and bearer-token authentication. It does not reuse Developer Compliance records.

## Included
- Encrypted customer identity fields.
- One KYC profile per existing user.
- Private document uploads, SHA-256 integrity hashes and admin-only downloads.
- Submission, review, additional-information, approval and rejection workflows.
- Immutable review-event records and ActivityLogger events.
- Admin API routes protected by the existing authenticated, account-ready, admin middleware.
- A reusable `EnsureCustomerKycVerified` middleware for financial authorization routes.

## Apply
1. Back up the current source and database using your established procedure.
2. Copy the patch contents into the project root, preserving paths.
3. Run `php artisan migrate --pretend` and inspect the SQL.
4. Confirm `.env.testing` and `phpunit.xml` target `afrik_wallet_test`.
5. Run `php artisan migrate` only after confirming the active connection is the intended development/test database. Do not run this against production as part of this patch validation.
6. Run focused KYC tests and then the regression suite on the test database.

## Customer API
- `GET /api/kyc`
- `PUT /api/kyc/profile`
- `POST /api/kyc/documents` (multipart field `document`, plus `document_type`)
- `POST /api/kyc/submit`

The existing `/api/auth/me` response now includes `kyc_status` and `kyc_verified`, and the KYC profile belongs to the same UUID user record used by the existing bearer-token authentication.

All customer routes use the existing `AuthenticateUserApiToken` middleware. KYC onboarding is available before `EnsureUserAccountReady`, so a customer can submit KYC without being locked out of the onboarding flow.

## Admin API
- `GET /api/admin/kyc/applications`
- `GET /api/admin/kyc/applications/{profile}`
- `POST /api/admin/kyc/applications/{profile}/start-review`
- `POST /api/admin/kyc/applications/{profile}/request-information`
- `POST /api/admin/kyc/applications/{profile}/approve`
- `POST /api/admin/kyc/applications/{profile}/reject`
- `POST /api/admin/kyc/applications/{profile}/documents/{document}/review`
- `GET /api/admin/kyc/applications/{profile}/documents/{document}/download`

Approval requires accepted documents in each configured required document group. The default Cameroon onboarding requires one accepted national ID or passport, plus proof of address. Adjust this policy only after compliance review.

## Important integration note
`EnsureCustomerKycVerified` is included as a reusable middleware but is not automatically attached to existing payout authorization routes in this onboarding patch. Attach it to financial authorization endpoints only after the KYC workflow is migrated, admin-reviewed and tested, then update existing payout test fixtures to use verified KYC profiles. This avoids unexpectedly changing live transaction authorization during initial KYC rollout.

The KYC workflow is an operational control, not a guarantee of legal or regulatory compliance. Country-specific requirements, retention periods, screening sources and limits require compliance/legal approval.
