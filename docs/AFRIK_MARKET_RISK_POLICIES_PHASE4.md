# AFRIK Market Risk Policies, Phase 4

## Scope

This phase moves country/currency manual-review thresholds and hourly payout/Bitcoin velocity controls into database-backed market risk policies. Policies are keyed by country and denomination, where fiat uses the configured market currency and Bitcoin sends use `SAT`.

## Admin API

- `GET /api/admin/compliance/market-risk-policies`
- `GET /api/admin/compliance/markets/{country}/{currency}/risk-policy`
- `PUT /api/admin/compliance/markets/{country}/{currency}/risk-policy`

The update API accepts `manual_review_threshold_minor`, `max_transactions_per_hour`, `max_amount_per_hour`, `enabled`, and a mandatory `reason`. Country must already exist in the payout market database. Fiat currency must be configured for that market. `SAT` is accepted for Bitcoin risk controls.

All updates are transactional and activity-audited. No credentials or provider payloads are involved.

## Migration and compatibility

Migration `2026_12_19_130000_create_payout_market_risk_policies.php` creates the policy table and imports configured legacy `PAYOUT_RISK_MANUAL_REVIEW_THRESHOLDS` and `CUSTOMER_KYC_RISK_VELOCITY_LIMITS` entries once. Existing configuration remains a temporary fallback when a scope has no database policy, to avoid silently dropping risk controls for newly introduced markets during rollout. Database policies take precedence.

`PayoutRiskAssessmentService` now reads country/currency and SAT policies from the database. `CustomerKycEligibilityService` resolves legacy payout currency through database market configuration rather than the shared country-to-currency map. The legacy Cameroon BTC mobile-money payout model remains a compatibility boundary and still stores its amount in XAF-specific columns; it is not redesigned in this phase.

## Verification

Run `php artisan migrate --force`, then `php artisan test --filter=AdminPayoutMarketRiskPolicyApiTest`, the existing risk assessment tests, and finally `php artisan test`.
