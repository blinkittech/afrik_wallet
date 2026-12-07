# Security Policy

## Supported deployment posture

This project handles financial operations. Run it behind HTTPS, use private network connectivity for Bitcoin Core and LND, store credentials in a secrets manager or protected environment, and restrict database access.

The sample environment disables Bitcoin payouts, broadcasts, Lightning, Payout Rails, and BTC-to-Momo(Fiat) operations by default.

## Reporting vulnerabilities

Do not publish exploitable vulnerabilities, credentials, provider tokens, macaroons, private keys, or customer information in public issues. Contact the maintainers privately with a minimal reproduction and impact description.

## Financial safety

Do not bypass idempotency, ledger checks, reservation controls, two-factor authorization, provider verification, or reconciliation safeguards. An unknown external outcome must remain pending until it can be authoritatively reconciled.

## Secrets

Never commit:

- `.env` files or production environment values.
- Bitcoin Core RPC credentials.
- LND macaroons or TLS private keys.
- Local Payout credentials, tokens, or webhook secrets.
- Customer personal data or unredacted production logs.
