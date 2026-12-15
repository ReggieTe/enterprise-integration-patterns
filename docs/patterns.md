# Taking the patterns to production

The code uses in-memory stores so that every behaviour is tested deterministically. This page gives the
storage and runtime details a production version needs, using PostgreSQL. The same approach in a running
system is in [SiloKit module-core](https://github.com/Silokit/module-core) (`src/Core/Idempotency`,
`src/Core/Event/OutboxRelay.php`, `src/Core/Postgres/PgOutbox.php`).

## Idempotency keys

```sql
CREATE TABLE idempotency_keys (
    key          text PRIMARY KEY,
    fingerprint  text        NOT NULL,
    status       text        NOT NULL CHECK (status IN ('in_progress', 'completed')),
    token        text        NOT NULL,   -- fencing token, new on every (re)claim
    lease_until  timestamptz NOT NULL,
    result       jsonb,
    created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON idempotency_keys (created_at);  -- for expiry (keep keys longer than any retry window)
```

Reserve atomically, in one statement. The row comes back only if this caller now holds the key:

```sql
INSERT INTO idempotency_keys (key, fingerprint, status, token, lease_until)
VALUES (:key, :fp, 'in_progress', :token, now() + :lease * interval '1 second')
ON CONFLICT (key) DO UPDATE
   SET token = EXCLUDED.token, lease_until = EXCLUDED.lease_until
 WHERE idempotency_keys.status = 'in_progress'
   AND idempotency_keys.fingerprint = EXCLUDED.fingerprint
   AND idempotency_keys.lease_until < now()
RETURNING token;
```

Complete and release only with the token you were given. If no row is updated, your lease expired and
another worker owns the key (`LeaseLost`): don't record your result.

```sql
UPDATE idempotency_keys SET status = 'completed', result = :result
 WHERE key = :key AND token = :token AND status = 'in_progress';

DELETE FROM idempotency_keys
 WHERE key = :key AND token = :token AND status = 'in_progress';
```

Fencing protects the local record. A stale worker's *side effect* (an ERP call made before it noticed it
lost the lease) is covered by sending the same idempotency key to the ERP. Set the lease well above the
operation's timeout so takeovers only happen to workers that are truly stuck.

No row returned: `SELECT status, fingerprint, result` to tell *completed* (replay `result`), *in progress*
and *conflict* (different fingerprint) apart.

Keep keys for longer than the longest retry window of every sender (providers commonly retry for up to
3 days).

## Outbox

```sql
CREATE TABLE outbox (
    sequence        bigserial PRIMARY KEY,
    id              uuid        NOT NULL UNIQUE,
    aggregate_id    text        NOT NULL,
    type            text        NOT NULL,
    payload         jsonb       NOT NULL,
    correlation_id  text        NOT NULL,
    status          text        NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'published', 'parked')),
    attempts        int         NOT NULL DEFAULT 0,
    next_attempt_at timestamptz,
    last_error      text,
    created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX outbox_unpublished ON outbox (sequence) WHERE status <> 'published';
```

Write the row in the same transaction as the business change. To run several relays, each claims a batch
with:

```sql
SELECT * FROM outbox
 WHERE status <> 'published'
 ORDER BY sequence
 LIMIT 100
 FOR UPDATE SKIP LOCKED;
```

Per-order ordering across several relays also needs the relays to partition by `aggregate_id` (for example
`hashtext(aggregate_id) % :relays = :me`), or an advisory lock per aggregate. Otherwise two relays can
publish two events of one order concurrently.

`bigserial` sequences can commit out of order under concurrency. If strict global order matters, the relay
should skip rows newer than the oldest in-flight transaction (`pg_snapshot_xmin`), or order per aggregate
only, as this code does.

## Dead letters

Store them in a table with the full message, the reason, the last error, the attempt count and timestamps.
Alert on any insert. Redrive is an operator action, with the cause fixed first. Never auto-redrive in a loop.

## Retry schedule

Defaults here: up to 6 attempts, 2 s base, 15 min cap, full jitter. Respect `Retry-After` from the ERP when
it sends one. With Symfony Messenger, the same policy maps to a transport's `retry_strategy`
(`max_retries`, `delay`, `multiplier`, `max_delay`, `jitter`) plus a `failure_transport` as the dead-letter
store.

## Secrets

Webhook secrets come from the environment or a secrets manager, never from code. Rotate by adding the new
secret first (`SignatureVerifier` accepts several), switching the sender, then removing the old one.

## Metrics to alert on

| Metric | Alert when |
|---|---|
| `messages_dead_lettered_total` | any increase |
| `outbox_parked_total` | any increase |
| `webhooks_total{result=rejected}` | sudden rise (wrong secret after a rotation, or an attack) |
| `messages_retried_total` | sustained rise (the ERP is degrading) |
| Oldest unpublished outbox row | older than 5 minutes |
| Reconciliation `missing_in_erp`, `mismatches`, `duplicates_in_erp` | not zero |
