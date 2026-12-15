# Failure scenarios

What goes wrong in a commerce-to-ERP integration, what this code does about it, and the test that
proves it. Test paths are relative to `tests/`.

| # | What happens | What the code does | Result | Test |
|---|---|---|---|---|
| 1 | The provider sends the same webhook twice (its retry, or a network replay) | Idempotency key `webhook:<event id>`; the stored result is replayed | One ERP document; second call answers `200 duplicate` | `Unit/WebhookControllerTest::testReplaysDuplicatesWithoutCallingTheErpAgain` |
| 2 | Someone posts a forged or modified webhook | HMAC check on the raw body before parsing | `401`, nothing processed | `Unit/WebhookControllerTest::testRejectsABadSignatureWithoutProcessing`, `Unit/SignatureVerifierTest` |
| 3 | A captured webhook is replayed hours later | Timestamp is inside the signature and must be within 5 minutes | `401` | `Unit/SignatureVerifierTest::testRejects` (replayed: too old) |
| 4 | The same event id arrives with a different body | Request fingerprint differs from the stored one | `422`, logged as a conflict | `Unit/WebhookControllerTest::testRefusesAReusedEventIdWithDifferentContent` |
| 5 | Two deliveries of one event arrive at the same moment | The second finds the key reserved | `409` with `Retry-After`; it later gets the stored result | `Unit/IdempotentExecutorTest::testRejectsADuplicateWhileTheFirstIsRunning` |
| 6 | A worker dies mid-operation | Its reservation has a lease; after the lease expires another worker takes over | No stuck orders | `Unit/IdempotentExecutorTest::testTakesOverAKeyWhoseWorkerDied` |
| 6b | A worker stalls past its lease, another takes over, then the first one finishes | Each claim gets a fencing token; completing with a stale token fails with `LeaseLost` | The new owner's result stands; the stale result is discarded | `Unit/IdempotentExecutorTest::testAStaleWorkerCannotCompleteAKeyItNoLongerOwns` |
| 7 | The ERP times out or returns 5xx | Released key, `503` to the provider, or backoff with full jitter in a worker | Retried; one ERP document | `Unit/WebhookControllerTest::testAsksTheProviderToRetryWhenTheErpIsDown`, `Unit/RetryingProcessorTest` |
| 8 | The ERP creates the order but the response is lost | The retry sends the same idempotency key to the ERP | The ERP returns the existing document | `Scenario/FailureScenariosTest::testLostResponseDoesNotCreateASecondErpDocument` |
| 9 | The ERP is down longer than the retry budget | Dead-lettered with the reason and last error; reconciliation reports it; an operator redrives | Order synced once the ERP is back | `Scenario/FailureScenariosTest::testAnOutageIsCaughtByReconciliationAndRepairedByRedrive` |
| 10 | The order's totals don't add up (rounding bug, bad extension) | Mapper refuses: qty × price = row, Σ rows = subtotal, subtotal − discount + shipping + tax = grand total | Dead-lettered, ERP never called; provider gets `200` so it stops resending | `Unit/WebhookControllerTest::testDeadLettersAnOrderThatDoesNotAddUpAndStopsTheProviderRetrying`, `Unit/OrderMapperTest` |
| 11 | An amount arrives as a float | Contract and mapper both require integer minor units | Rejected | `Contract/ContractTest::testFloatsAreNotValidMinorUnits` |
| 12 | Commerce adds a field without telling the ERP team | Schemas use `additionalProperties: false` | The contract test fails in CI | `Contract/ContractTest::testUnknownFieldsAreRejectedSoDriftIsNoticed` |
| 13 | The outbox relay crashes after publishing but before marking the row | The row is published again (at least once) | The idempotent consumer absorbs it: one ERP document | `Scenario/FailureScenariosTest::testOutboxRedeliveryIsAbsorbedByTheIdempotentConsumer` |
| 14 | `order.placed` fails but `order.canceled` for the same order is ready | The relay holds later events for that order | Events reach the ERP in order; other orders keep flowing | `Unit/OutboxRelayTest::testAFailureHoldsBackLaterEventsForTheSameOrderOnly` |
| 15 | Someone edits an order by hand in the ERP | Reconciliation compares currency, total and mapped status | Reported for manual review, never overwritten automatically | `Scenario/FailureScenariosTest::testAManualErpEditShowsUpAsAMismatch` |
| 16 | A manual import creates a second ERP document for an order | Reconciliation groups ERP documents by reference | Reported as a duplicate to void | `Unit/ReconcilerTest::testFindsEveryKindOfDrift` |
| 17 | An order placed a minute ago isn't in the ERP yet | Grace window (default 15 minutes) | Reported as in flight, not as missing | `Unit/ReconcilerTest::testInFlightOrdersAloneAreClean` |
| 18 | An untrusted `X-Correlation-Id` header carries a newline | Header is validated before it reaches the logs | Falls back to the event id | `Unit/WebhookControllerTest::testDropsUnsafeCorrelationIds` |

## Not covered here

- **Exactly-once delivery** isn't possible across a network. The design is at-least-once delivery plus
  idempotent consumers, which gives effectively-once *effects*.
- **An ERP that ignores idempotency keys.** Scenario 8 then needs a lookup by external reference before
  each create (`GET ?external_reference=...`). Add that to the ERP adapter.
- **Persistence.** The stores are in memory. [`patterns.md`](patterns.md) gives the PostgreSQL schema and
  queries a production version needs.
