# AFRIK customer-auth integration patch

See `README-INSTALL.md` at the package root for the one-command installer, backup behavior, preflight checks, migrations, and test commands.

This patch integrates customer authentication with the existing custodial wallet core using the existing `users.uuid`, wallet, ledger, balance, Bitcoin, Lightning, Mobile Money, and activity-log architecture. It does not create a parallel wallet or balance store.

Important: customer wallet-read endpoints are included. Customer financial write endpoints for Bitcoin withdrawals, Lightning sends, and Mobile Money payouts are not included in this patch. The existing Developer API remains separate and unchanged in its authorization model.
