# AFRIK to N9NE notification dispatch

## Ownership

AFRIK owns notification event creation, recipient identity, the durable
`bitcoin_notification_events` outbox, delivery attempts, retry scheduling and
failure state. N9NE owns email presentation, templates and the actual email
transport.

There is one receiving endpoint, implemented by N9NE:

```http
POST /api/internal/notifications/dispatch
```

AFRIK does not expose one endpoint per notification type and does not render
email templates.

## AFRIK configuration

Configure these values in AFRIK's environment:

```dotenv
N9NE_URL=https://your-n9ne-host
N9NE_NOTIFICATION_SECRET=replace-with-a-long-random-shared-secret
N9NE_NOTIFICATION_TIMEOUT=15
N9NE_NOTIFICATION_DISPATCH_ENABLED=false
```

Use the same secret in N9NE. Do not commit the secret or include it in logs.
Keep `N9NE_NOTIFICATION_DISPATCH_ENABLED=false` while preparing the AFRIK
patch and until N9NE's endpoint is deployed and verified. While disabled, the
scheduled AFRIK command leaves outbox events pending and does not consume retry
attempts. Set it to `true` only after N9NE is ready. After changing environment
values, rebuild Laravel's configuration cache.

## Request contract

AFRIK sends JSON containing:

- `event_id`: stable outbox event key, also used as the idempotency key.
- `event_type`: canonical notification type.
- `source`: always `afrik`.
- `occurred_at`: ISO-8601 event creation time.
- `recipient`: AFRIK user UUID, verified email address and verification flag.
- `subject`: source model type and record ID.
- `data`: event-specific transaction details.

Supported canonical event types:

- `btc.deposit.credited`
- `btc.payout.broadcast`
- `btc.payout.confirmed`
- `btc.payout.failed`
- `lightning.payment.received`
- `lightning.payment.sent`
- `lightning.payment.failed`

The event type is an extensible string. The seven types above are the required
BTC and Lightning types for this integration. Existing AFRIK fiat-payout
outbox event types are also forwarded through this same endpoint unchanged,
so the transport does not need a new endpoint when another notification type
is introduced.

The request includes:

- `Idempotency-Key`: same stable event key as `event_id`.
- `X-AFRIK-Timestamp`: Unix timestamp.
- `X-AFRIK-Signature`: `sha256=` followed by the HMAC-SHA256 of
  `<timestamp>.<exact raw request body>`, using `N9NE_NOTIFICATION_SECRET`.

N9NE must verify the timestamp within a short replay window, compare the HMAC
using a constant-time comparison, and persist/deduplicate `event_id` before
sending. A duplicate event must return a successful response without sending
another email. N9NE must not trust unsigned recipient or event data.

## Delivery and retries

The existing AFRIK scheduler continues to run
`bitcoin:notifications:send --limit=50` every minute. The command claims
outbox rows with a database lock, sends them to the single N9NE endpoint, and
marks them sent only after N9NE returns a 2xx response. Failures are recorded
and retried using the existing backoff policy, with a maximum of ten attempts.

A successful response means N9NE accepted responsibility for the event. It
does not claim that the recipient's mailbox accepted or displayed the email.
N9NE should retain its own delivery status for provider-level failures.

## Operational safety

Notification dispatch is separate from Bitcoin and Lightning settlement.
A notification failure never rolls back a ledger entry, changes a payout
status, or triggers a transaction broadcast. The dispatcher does not call
Bitcoin Core or LND.
