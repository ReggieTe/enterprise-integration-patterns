# Enterprise integration patterns (PHP / Symfony)

[![CI](https://github.com/ReggieTe/enterprise-integration-patterns/actions/workflows/ci.yml/badge.svg)](https://github.com/ReggieTe/enterprise-integration-patterns/actions/workflows/ci.yml)

Reference implementations of the patterns that keep a **commerce → ERP integration** correct when the
network, the ERP or the people involved misbehave. Each pattern is small, framework-independent PHP 8.2+,
has tests, and is tied to a documented failure scenario.

The running example: an order placed on a commerce platform (such as Adobe Commerce) has to become
**exactly one** sales order in the ERP, with the **right amounts**, and the two systems have to **stay in
step** afterwards.

## Patterns

| Pattern | What it protects against | Code |
|---|---|---|
| **Signed webhook receiver** | Forged, modified or replayed requests | [`Webhook/SignatureVerifier`](src/Webhook/SignatureVerifier.php), [`Webhook/WebhookReceiver`](src/Webhook/WebhookReceiver.php), [`Symfony/WebhookController`](src/Symfony/WebhookController.php) |
| **Idempotency** | Duplicate deliveries, concurrent retries, crashed workers | [`Idempotency/IdempotentExecutor`](src/Idempotency/IdempotentExecutor.php) |
| **Retry with backoff + dead-letter** | Outages; poison messages blocking a queue | [`Retry/RetryingProcessor`](src/Retry/RetryingProcessor.php), [`Retry/RetryPolicy`](src/Retry/RetryPolicy.php) |
| **Transactional outbox** | Orders without events (or the reverse); out-of-order events | [`Outbox/OutboxRelay`](src/Outbox/OutboxRelay.php) |
| **Commerce → ERP order sync** | Duplicate ERP documents; wrong amounts; floats near money | [`Sync/OrderSyncHandler`](src/Sync/OrderSyncHandler.php), [`Sync/OrderMapper`](src/Sync/OrderMapper.php) |
| **Contract tests** | Payload changes that break the other side | [`contracts/`](contracts), [`tests/Contract`](tests/Contract/ContractTest.php) |
| **Reconciliation** | Silent drift: manual edits, lost messages, double imports | [`Reconciliation/Reconciler`](src/Reconciliation/Reconciler.php) |
| **Observability** | Not knowing what happened to an order | [`Observability/`](src/Observability) (correlation ids, counters) |

## How it fits together

```mermaid
flowchart LR
    C[(Commerce<br/>order + outbox<br/>one transaction)] -->|relay| W[Signed webhook]
    W --> V{Verify HMAC}
    V --> I{Idempotent?}
    I --> M[Map + check totals]
    M --> E[(ERP<br/>idempotency key)]
    E -. timeout / 5xx .-> R[Retry with jitter]
    R -. exhausted .-> D[(Dead letters)]
    M -. does not add up .-> D
    X[Reconciler] -. compares .-> C
    X -. compares .-> E
    X -->|resync| D
```

More detail, with a sequence diagram and a table of which mechanism gives which guarantee, is in
[docs/architecture.md](docs/architecture.md).

## Failure scenarios

[docs/failure-scenarios.md](docs/failure-scenarios.md) lists 19 situations, each with the test that
proves the behaviour. Some of them:

- **The ERP creates the order but the response is lost.** The retry sends the same idempotency key, and the
  ERP returns the existing document. Result: one sales order, not two.
- **The ERP is down for an hour.** The message is retried with backoff, then dead-lettered. Reconciliation
  reports the order as missing from the ERP, and a redrive syncs it once the ERP is back.
- **An extension produces totals that don't add up.** The mapper refuses the order before the ERP is called,
  and the webhook still answers 200 so the sender stops retrying a message that can't succeed.
- **The outbox relay dies after publishing.** The event goes out twice, and the idempotent consumer turns
  that into one ERP document.
- **`order.canceled` is ready while `order.placed` is still failing.** The relay holds that order's later
  events back, and other orders keep flowing.

## Examples

| File | What it is |
|---|---|
| [`examples/order-placed.json`](examples/order-placed.json) | A signed-webhook body from commerce (amounts in cents) |
| [`examples/erp-sales-order.json`](examples/erp-sales-order.json) | What the mapper sends to the ERP for it |
| [`examples/order-placed.invalid-totals.json`](examples/order-placed.invalid-totals.json) | Valid against the schema, but one cent out: dead-lettered |

Webhook signature header: `Webhook-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`.

## Run the tests

```bash
composer install
vendor/bin/phpunit
```

70 tests: unit tests per pattern, contract tests against the JSON Schemas, and end-to-end failure scenarios
that wire the webhook, sync, retry, outbox, ERP and reconciliation together in memory.

## Use it in Symfony

```yaml
# config/services.yaml (sketch)
services:
  Eip\Clock\Clock: '@Eip\Clock\SystemClock'
  Eip\Clock\SystemClock: ~
  Eip\Webhook\SignatureVerifier:
    arguments: [['%env(COMMERCE_WEBHOOK_SECRET)%'], '@Eip\Clock\Clock']
  Eip\Webhook\WebhookReceiver:
    arguments:
      $handlers: { 'order.placed': '@Eip\Sync\OrderSyncHandler' }
  Eip\Symfony\WebhookController:
    tags: ['controller.service_arguments']
  # plus your IdempotencyStore, DeadLetterStore, ErpClient and Telemetry implementations
```

```yaml
# config/routes.yaml
commerce_webhook:
  path: /webhooks/commerce
  methods: [POST]
  controller: Eip\Symfony\WebhookController
```

## Scope and limits

- The stores (idempotency, outbox, dead letters) are **in memory**, so behaviour is deterministic in tests.
  [docs/patterns.md](docs/patterns.md) gives the PostgreSQL schema and queries for production: atomic
  key reservation, `FOR UPDATE SKIP LOCKED` relays, retention and alerting.
- `InMemoryErp` stands in for SAP, Dynamics 365, NetSuite or Sage. A real adapter maps their errors to
  `ErpUnavailable` (retry) or `ErpRejected` (dead-letter).
- This is a reference, not a drop-in package. The patterns are the same ones I use in production commerce
  and payment work; the code here is written for reading.

## Layout

```
src/
  Clock/            injectable time
  Webhook/          signature verification and the receiver
  Idempotency/      executor and store
  Retry/            policy, processor, dead letters
  Outbox/           transactional outbox and relay
  Sync/             order mapping, money, ERP port, sync handler
  Reconciliation/   reconciler and report
  Observability/    telemetry interface, in-memory and JSON-lines adapters
  Symfony/          HTTP controller
contracts/          JSON Schemas (order.placed v1, ERP sales order v1)
examples/           example payloads
docs/               architecture, failure scenarios, production notes
tests/              Unit, Contract, Scenario
```

## License

[MIT](LICENSE)
