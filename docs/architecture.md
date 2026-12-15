# Architecture

The repository models one integration end to end: a commerce platform (for example Adobe Commerce)
places an order, and the order must land in the ERP exactly once, with the right amounts, and stay in step
afterwards.

## Components

```mermaid
flowchart LR
    subgraph Commerce["Commerce platform"]
        O[(sales_order)]
        OB[(outbox)]
        O -. same transaction .- OB
    end

    OB -->|OutboxRelay<br/>at least once, ordered per order| Q[[queue / webhook]]
    Q -->|signed POST| W[WebhookController<br/>Symfony]
    W --> V{SignatureVerifier}
    V -- invalid --> R401[401]
    V -- valid --> I{IdempotentExecutor<br/>webhook:event_id}
    I -- duplicate --> R200d[200 duplicate]
    I -- new --> H[OrderSyncHandler]
    H --> M[OrderMapper<br/>minor units, totals check]
    M -- does not add up --> DLQ[(dead letters)]
    M --> I2{IdempotentExecutor<br/>erp-sales-order:increment_id}
    I2 --> E[ErpClient<br/>idempotency key sent too]
    E -- 5xx / timeout --> RP[RetryingProcessor<br/>backoff + jitter]
    RP -- retries left --> H
    RP -- exhausted --> DLQ
    E --> ERP[(ERP)]

    REC[Reconciler] -. reads .-> O
    REC -. reads .-> ERP
    REC --> ACT[resync / manual review]
    ACT -. redrive .-> DLQ
```

## Happy path

```mermaid
sequenceDiagram
    participant C as Commerce
    participant R as OutboxRelay
    participant W as WebhookController
    participant S as OrderSyncHandler
    participant E as ERP

    C->>C: BEGIN; insert order; insert outbox row; COMMIT
    R->>W: POST order.placed (t=..., v1=HMAC)
    W->>W: verify signature on raw body, check timestamp window
    W->>W: reserve idempotency key webhook:evt_...
    W->>S: handle(message)
    S->>S: map, check qty x price, subtotal, grand total
    S->>E: createSalesOrder(payload, key=erp-sales-order:100004211)
    E-->>S: SO000001
    S-->>W: {erp_document: SO000001}
    W->>W: store result against the key
    W-->>R: 200 processed
    R->>C: mark outbox row published
```

## Where each guarantee comes from

| Guarantee | Mechanism | Code |
|---|---|---|
| Only the real sender is processed | HMAC-SHA256 over `timestamp.body`, constant-time compare, 5-minute window, several secrets for rotation | `src/Webhook/SignatureVerifier.php` |
| An order and its event can't disagree | Transactional outbox | `src/Outbox/` |
| Events for one order arrive in order | Relay blocks an order's later events while an earlier one is unpublished | `src/Outbox/OutboxRelay.php` |
| Retries don't duplicate work | Idempotency store (local) + idempotency key sent to the ERP (remote) | `src/Idempotency/`, `src/Sync/OrderSyncHandler.php` |
| Outages don't lose orders | Exponential backoff with full jitter, then a dead-letter store with redrive | `src/Retry/` |
| Wrong amounts never reach the ERP | Integer minor units end to end, sums checked before sending | `src/Sync/OrderMapper.php`, `src/Sync/MinorUnits.php` |
| Payload shape changes are caught early | JSON Schema contracts, tested on both sides | `contracts/`, `tests/Contract/` |
| Drift is found, not assumed away | Scheduled reconciliation with a grace window for in-flight orders | `src/Reconciliation/` |
| Every step can be traced | Correlation id on every log line and counter | `src/Observability/` |

## Framework boundary

Everything under `src/` except `src/Symfony/` is plain PHP with no framework dependency. Time, storage,
the ERP and telemetry are interfaces, so the patterns are tested deterministically in memory and can be
wired into Symfony (Messenger, Doctrine), Laravel, or a Magento module. `src/Symfony/WebhookController.php`
shows the HTTP edge in Symfony.
