# ADR 006 — Guest Checkout Coordination, Payments and Cross-Context Consistency

- **Status:** Accepted for the coordination protocol and the commercial-snapshot policy (B47-B-1), with the approved v4.1 precision recorded in the Block 01 design review v15 (`RELEASED` vs `ALREADY_RELEASED`, persisted state/original-reason compatibility, `deadlineMismatch` and immutable original fingerprint, authoritative `Get` after the deadline, canonical persisted HTTP response, and snapshot capture/copy in the Block 01 plan). These clarifications do not reopen B47-B-1, B42/B49, B46 or literal HTTP replay. The line-replacement contract detail recorded in the Task008 specification remains **proposed pending explicit approval** and is outside Block 01.
- **Date:** 2026-12-10
- **Resolves:** OD-001 and OD-006
- **Related:** ADR 002, ADR 003, ADR 004, ADR 005; Task008

## Context

Task007 delivered Orders creation, retrieval and cancellation without confirmation. Inventory (Task006) can reserve stock atomically in its own transaction, but its batch contract generates reservation identifiers internally, is not idempotent across retries, does not release idempotently and has no reservation expiry. No Payments context, checkout attempt, price snapshot, guest buyer snapshot, secure guest access, durable notification or Stripe integration exists.

Task008 adds a complete guest checkout: atomic reservation with a 15-minute hold, Stripe-hosted card payment with automatic capture, order confirmation only after verified capture and a still-valid reservation, cancellations, refunds, order-inactivity expiry after 24 hours, progressive payment reconciliation, and buyer notifications.

The following decisions were functionally agreed and are recorded here. Implementation detail that is not yet approved is marked as proposed in the Task008 specification and must not be treated as decided until its documentation review is approved.

The v15 documentary revision records the approved v4.1 precision without changing these decisions. Block 01 is the checkout↔reservation coordination slice: its implementation plan includes capturing the order commercial snapshot and validating the attempt copy, but it does not enable real checkout, mount public checkout routes, or add guest tokens, feature flags or public recovery routes. B7 remains open, and the line-replacement contract detail is outside Block 01.

## Decision

### 1. Bounded-context ownership

- **Orders** owns the `Order` aggregate, order lines, commercial snapshots (unit price, currency and line total per line, order total and line revision), the guest buyer snapshot, secure guest-access tokens, `CheckoutAttempt` aggregates and use cases, and buyer notification intents.
- **Inventory** owns stock, availability and reservations, including the identity and idempotency of reservation requests and reservation expiry.
- **Payments** (new bounded context) owns `Payment` and `Refund` aggregates, Stripe Checkout Sessions and PaymentIntents as provider references, refunds, and its own registry of verified provider webhook events.
- **Checkout is not a new bounded context in Task008.** The checkout process lives in Orders with its own `CheckoutAttempt` aggregate and use cases, coordinating Inventory and Payments through their public application contracts. It may be extracted later if its complexity justifies it.
- **Product prices** (`product_prices`, EUR, minor units) are owned by Orders in the MVP and loaded by seeders. There is no price-administration endpoint in this task. Prices are read behind an Orders application contract.

### 2. Cross-context coordination (resolves OD-001)

No transaction spans bounded contexts and no context accesses another context's persistence. Coordination is synchronous where an immediate authoritative answer is required and asynchronous (Outbox/RabbitMQ) for facts:

1. Orders starts a checkout attempt and copies the order's immutable snapshot of lines, unit prices, currency, line totals, total and line revision into the attempt without repricing.
2. Once the attempt is persisted, Orders requests an atomic batch reservation from Inventory through its application boundary, with no Orders lock held during the call. Inventory either reserves every line or none, and reports every line that cannot be reserved.
3. Only after a successful reservation does Payments create a Stripe-hosted Checkout Session for the persisted amount. Stripe calls never run inside a database transaction holding locks.
4. The order is confirmed only when the payment is **verified as captured** (authoritative PaymentIntent/session state, not a redirect or a synchronous HTTP response) **and** the reservation is still valid. Verified capture puts the attempt in a distinct `Captured` state (confirmation pending) — an interrupted confirmation never marks the checkout completed. Inventory confirms the hold atomically (clearing its expiry) as part of this step.
5. Compensation is explicit: failed or expired attempts release the reservation idempotently; a captured payment that cannot lead to confirmation produces a full refund; a cancelled order never becomes confirmed.
6. Interrupted operations are recovered by durable sweeps (expirations and reconciliation, §4–§6), not by assuming any step completed.

### 2.1 Commercial snapshot ownership (B47-B-1)

- Orders is the only context that reads `product_prices` and the only capture point for commercial snapshots. Capture happens at **order creation** and at each **explicit line replacement**; the order stores the complete snapshot for that line revision, including unit price, currency, line total and order total.
- A checkout attempt copies the order's snapshot at attempt creation, including `lineRevision`, without reading `product_prices` and without repricing. The copy is immutable and is the amount used for payment, confirmation, refund and notification.
- Before the attempt is committed, Orders validates that the copied lines, totals, currency and revision are complete and equal to the order's snapshot. The validation also enforces arithmetic consistency: `lineTotal = quantity × unitPrice` for every line, `orderTotal = Σ lineTotal`, and the same currency on every line and on the order total. If the snapshot is missing or inconsistent, the attempt is rejected before any Inventory call; nothing is corrected or recalculated, and there is no backfill from current prices.
- Price changes after order creation or line replacement never rewrite existing order or attempt snapshots. A new attempt after a previous failure copies the same order snapshot unless the buyer explicitly replaces lines, which creates a new order revision.
- Orders created before the snapshot policy without a complete commercial snapshot are not checkoutable. Recovering them through an explicit line replacement or requiring a new order is a Block 02 policy decision; automatic backfill is forbidden.
- The Block 01 implementation plan includes capturing the order snapshot at creation and copying/validating it into the attempt before the initial commit, without enabling real checkout, mounting `POST/GET /orders/{orderId}/checkout`, or adding guest tokens, feature flags or public recovery routes. B7 remains open; the line-replacement contract (§7) is outside Block 01.

### 3. Reservation request identity (resolves OD-006)

The Inventory batch-reservation contract must become safe to retry across processes:

- The caller supplies a `reservationRequestId` and deterministic per-line `reservationId` values.
- Inventory persists the request identity, a fingerprint of its parameters and the resulting reservation identifiers/outcome atomically with the reservation.
- Repeating the same request identity with the same parameters returns the original outcome without creating new reservations.
- Reusing the same identity with different parameters is a conflict error.
- Release is idempotent: releasing an already-released reservation succeeds without effect; an unknown reservation identifier is an error.
- Inventory reports **all** lines that cannot be reserved (unknown product or insufficient available quantity), not only the first failure.
- Reservations carry an expiry (15 minutes by default, configurable). Expiry is authoritative in Inventory state; an expired reservation cannot confirm an order.
- The reservation fingerprint `F_R` is immutable and computed from the original request parameters (`orderId`, original deadline persisted as `storedExpiresAt`, lines and `reservationId`s). Orders computes `expectedFingerprint` once with the original `E` and validates `response.fingerprint == expectedFingerprint` and `response.storedExpiresAt == E`; it never recalculates `F_R` with another deadline. `ReserveStockBatch` replay and `GetReservationRequest` return `reservationRequestId` and the authoritative `expiresAt`/state but never `deadlineMismatch`; an `expiresAt` different from `E`, a missing field or incoherent fingerprint/lines is `UNKNOWN`/integrity, never ordinary `Active`, E-B or `Expired`.
- `ReleaseReservationBatch` declares mandatory fields per variant: `RELEASED` and `ALREADY_RELEASED` carry `reservationRequestId`, `fingerprint`, `outcome=RESERVED`, `expectedLineCount`, `storedExpiresAt`, boolean `deadlineMismatch`, `requestedReleaseReason`, `effectiveReleaseReason`, `originalReleaseReason`, complete `reservations[]` and `failures=[]`; `NO_HOLD` carries `reservationRequestId`, `fingerprint`, `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch`, `requestedReleaseReason` and `originalReleaseReason=null`; `HOLD_ACTIVE` carries `storedExpiresAt` and `deadlineMismatch`. A missing field is never assumed `false`; it yields `UNKNOWN`.
- `deadlineMismatch` compares the `expiresAt` sent in the `Release` call with `storedExpiresAt` and is independent of the fingerprint. With `storedExpiresAt == E`, `deadlineMismatch=true` means Orders sent a deadline other than `E`: a caller-parameter anomaly, not a legitimate deadline change; it never rewrites `storedExpiresAt` or `F_R`. If `storedExpiresAt != E`, it is identity/integrity incoherence → `UNKNOWN`/conflict, never ordinary E-B. `RELEASED + deadlineMismatch=true` requires `effective=original=integrity` and all lines `RELEASED`; `ALREADY_RELEASED + deadlineMismatch=true` preserves the persisted original reason and is classified as integrity/incident; `NO_HOLD + deadlineMismatch=true` is valid only as E-A of `None` and never `Expired`; `HOLD_ACTIVE` with `deadlineMismatch=true`, `false` with differing deadlines, or `true` with equal deadlines is invalid → `UNKNOWN`/incident.
- `RELEASED` means the current call closed an active hold: `effectiveReleaseReason` is non-null and equals the persisted `originalReleaseReason`; lines are `RELEASED`; without mismatch `effective=requested=original`, with mismatch `effective=original=integrity`. `ALREADY_RELEASED` means the hold was already closed: `effectiveReleaseReason=null` and `originalReleaseReason` is the persisted real reason, never the requested one. Persisted-state compatibility derives from the real origin: `expired` requires lines `EXPIRED`; `deadline`/`cancelled`/`incident`/`explicit`/`integrity` require `RELEASED`; `ALREADY_RELEASED` does not require `RELEASED` if the original close was the expiry sweep. The last requested operation never defines the expected state. Every E-B candidate must pass the 11 checks (identity, fingerprint, deadline, `outcome=RESERVED`/no failures, completeness, line content/IDs, all terminal, valid original reason, state/reason compatibility, operation/result coherence, no partial response); any missing or incoherent field is `UNKNOWN`/incident without terminal.
- `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + lines EXPIRED` with `storedExpiresAt == E` yields `Cancelled + Released` when `closingReason=cancelled` and `Failed(incident) + Released` with public `reason=incident` otherwise. Orders preserves `reservationState=Released` and `reservation_release_reason=expired`, records the incident/audit (deadlineMismatch, storedExpiresAt, sent deadline, original/effective reasons, `ALREADY_RELEASED`, lines `EXPIRED`), and never treats it as normal `Expired` or claims that `Release` closed the hold.

### 4. Checkout attempts and the three clocks

`CheckoutAttempt` is an independent aggregate owned by Orders. At most one attempt per order is active; finished attempts are preserved as history. A new attempt may start only when the previous attempt finished as `Failed` or `Expired` and the order is still active.

Three independent deadlines must not be conflated:

| Clock | Duration | Effect |
|---|---|---|
| Checkout attempt / reservation hold | 15 minutes (configurable) | At expiry, Payments requests Stripe to expire the session; Inventory reservation is released unless the payment is confirmed captured. Stripe sessions themselves carry `expires_at` of at least 30 minutes (Stripe minimum); 15 minutes is the StockFlow business deadline, enforced by the expire request and the race rules in `guest-checkout-and-payments.md` §4 |
| Order inactivity | 24 hours (configurable) from creation or from the latest attempt creation (reading the order does not renew it) | Order moves to `Cancelled`, active reservations are released and pending payment sessions are cancelled/expired |
| Unknown payment | 24 hours (configurable) | The payment requires operational review and an alert; it is never auto-marked `Failed` by time alone |

If the order expires while its payment is still unknown, the order becomes `Cancelled` but the financial case remains open for reconciliation; a later-confirmed capture triggers a full refund and buyer notification. Expiry of the order never closes the financial record by itself.

Writing the terminal `Expired` is serialized by locking the attempt row; the Orders clock is read after the lock (`decision_time`) and `reservation_deadline <= decision_time` remains part of the conditional write together with the status/lease guards. This keeps the deadline decision in the Orders transaction without evaluating it at the start of a statement that waited for the lock (B42/B49).

**Late initial reservation.** An initial `RESERVED` response with `ACTIVE` lines writes `Active` only when the complete validation succeeds and the post-lock `decision_time` is `< expiresAt`. If `decision_time >= expiresAt`, Orders never writes `Active`: it must call `GetReservationRequest(R, expiresAt)` with the same `reservationRequestId`; if all expected lines remain active, the attempt moves to `Releasing + ReleasePending` with `closingReason=deadline` and executes `ReleaseReservationBatch` with the same `R` and no new reservation; if the authoritative state is terminal, full E-B validation and classification apply; if the result is incomplete or unknown, the attempt stays non-terminal in `UNKNOWN` and the worker recovers it with the same `R`.

**E-B deadline gate and uniform terminal write protocol.** With `decision_time < expiresAt`, a valid E-B closure by `expired`/`deadline` writes no terminal and mutates neither state nor reservation; it preserves retry information and is re-evaluated once `decision_time >= expiresAt`. `Expired + Released` and `Failed(incident) + Released` are never written before the deadline; the gate applies before classifying `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + lines EXPIRED`. All terminal paths (`Expired`, `Failed`, `Cancelled`) use row lock, independent post-lock `decision_time`, tuple/lease guards and conditional update; 0 rows means reread the authoritative state and never retry with the same token/lease. `Expired` additionally keeps `reservation_deadline <= :decision_time` (B42/T4b compatible, not reopened).

**Canonical persisted HTTP responses.** Persisted idempotency responses are immutable and replayed literally. If `response_status`/`response_body` are `NULL` after the attempt commit, any process completing the response reads the authoritative attempt state, builds the first real response (`202` for non-terminal `Pending`/`Releasing`; `200` for `Active`/terminal) and persists it with `UPDATE ... WHERE response_status IS NULL AND response_body IS NULL`; 1 row sends without `Idempotent-Replayed`, 0 rows rereads and returns exactly the persisted canonical response with `Idempotent-Replayed: true`, discarding its local result. The attempt transition is independent of response persistence; the worker never writes idempotency; `GET` is read-only. The persisted `409` is replayed literally only with the same fingerprint; a different fingerprint returns `422 idempotency_key_reuse`.

### 5. Payments, Stripe and unknown outcomes

- Stripe is the initial provider, **test mode only**, through an application port in Payments with the Stripe SDK confined to Payments Infrastructure. Orders must not depend on Stripe types, identifiers or errors beyond Payments' public contracts.
- Only cards are accepted in the MVP; capture is automatic. Only a payment verified as captured allows confirmation.
- The synchronous Stripe response, webhooks and periodic reconciliation feed the same idempotent Payments processing. Buyer redirects are never authoritative.
- Every provider operation carries a locally persisted idempotency key. Keys are reused on retries of the same operation; a new charge/session is never created blindly while the previous outcome is unknown. The attempt identifier is stored in Stripe metadata and as `client_reference_id`. Recovery of an unknown Checkout Session creation uses exactly three mechanisms, in order: (1) idempotent re-creation with the same key inside Stripe's retention window (at least 24 hours, never treated as permanent); (2) direct retrieval once the Session or PaymentIntent identifier is known; (3) a bounded list-by-`created` scan matching `client_reference_id`/metadata locally, as a last resort. The Sessions list API does not filter by `client_reference_id`, so no lookup assumes it. If none resolves the session, it goes to operational review; after losing the idempotency window, no new session is created blindly for the unresolved operation.
- Unknown payment outcomes are reconciled progressively (initially every minute, then every five minutes, then every fifteen minutes) from durable schedule state. A timeout is never a definitive failure.
- Webhook authenticity is verified over the raw request body before recording. Verified provider events are stored in a Payments-owned registry keyed by provider event identifier and processed idempotently; duplicates repeat no effects. The existing RabbitMQ Inbox is not reused for external webhooks because its envelope assumes internal UUID event identifiers and second-precision timestamps.
- Refunds have their own lifecycle (`Pending -> Processing -> Succeeded|Failed`), their own idempotency key linked to the original payment, and are retried without ever creating a second refund. Money is considered returned only when Stripe confirms it; definitive failures raise operational alerts.

### 6. Notifications and periodic execution

- Buyer notifications are application-contract driven with Laravel Mail as the initial adapter (Mailpit locally) and no external e-mail provider.
- The **intent** to notify is persisted durably by the owning context in the same transaction as the business fact, with an idempotency key, states (`Pending|Claimed|Sent`, retryable failures return to `Pending`), claim-with-lease concurrency control and attempt tracking. Sending happens after commit; e-mail failures never interrupt payments, confirmations, cancellations or refunds. Delivery is **at-least-once**: a crash after SMTP acceptance but before the `Sent` mark is committed makes recovery resend, so a duplicate e-mail in that window is possible and accepted; this document never claims exactly-once e-mail delivery. `Sent` intents are never resent.
- The existing Outbox is used for facts between contexts, not as the e-mail delivery mechanism; no Notifications bounded context is created.
- Laravel Scheduler only triggers thin console commands that invoke Laravel-independent application use cases (expirations, reconciliation sweep, notification sending, Outbox publication). The database is the source of truth for due work, so periods missed while the application was stopped are recovered on restart. Supervisor/Docker must run the scheduler and the required publisher/consumer processes; Laravel queued Jobs are not used unless a real worker is implemented and verified first.
- **Non-terminal alerts (B51):** `stale` means no relevant progress across successive samples; `warning` and `critical` anchor to `reservation_deadline + 5/+15 min` and are independent of `updated_at`/`stale`; none terminalizes, releases a hold or replaces absence/release evidence. The read-only runtime evaluator/query and the external sample/deduplication/alert infrastructure are outside Block 01 (F5 is worker/recovery only); Block 01 keeps only runtime-invariant tests and test-side semantic tests with simulated samples, with no new runtime component or table. Adding that runtime later requires scope approval.

### 7. Order-line modification (policy decided; contract detail proposed)

The Task007 immutability rule evolves as follows (agreed policy):

- A `Pending` order may change its products and quantities only while it has no active checkout attempt and no live inventory reservations.
- Starting a checkout locks the lines: while an attempt is active, lines cannot change.
- When the attempt ends (`Failed`/`Expired`) and reservations are released, lines may change again while the order remains `Pending`.
- `Confirmed` and `Cancelled` orders never allow line changes.
- Prices are always recalculated server-side from the current price source; client-sent prices or totals are never authoritative.

The **exact application/HTTP contract and its concurrency mechanism are proposed in the Task008 specification and are not approved by this ADR**. They require explicit documentation review approval before implementation and are outside Block 01. Any acceptable contract must, at minimum, serialize line replacement and checkout-start on the **same order-row lock** and re-evaluate eligibility after acquiring that lock; the proposed mechanism and its verification are in `docs/architecture/guest-checkout-and-payments.md` §7.2 (G1) and §7.4.

### 8. Cancellation

- `Pending` and `Confirmed` orders can be cancelled; `Cancelled` is terminal and orders are never physically deleted or reactivated.
- Cancellation coordinates reservation release and pending-payment cancellation idempotently. The Task007 rule that rejects cancelling `Confirmed` orders with 409 is superseded.
- If payment capture is confirmed during a race with cancellation, the order must not become confirmed; the captured payment is refunded in full.

### 9. Ordering (OD-002)

No `aggregateVersion` is introduced by Task008. New cross-context consumers rely on explicit state machines, per-aggregate row locks and idempotent processing records instead of version ordering. OD-002 remains open.

## Consequences

- Confirmation requires three contexts to agree over time; correctness depends on durable attempt/payment/refund records, idempotent contracts and recovery sweeps rather than any shared transaction.
- Inventory's public reservation contract changes (caller-supplied identities, full failure reporting, idempotent release, expiry) — a deliberate, reviewed break with the Task006 contract, covered by updated tests.
- Orders' public contract changes (line modification, cancellation of confirmed orders, price snapshots, buyer data, totals) — Task007 behaviour changes only where this ADR and Task008 state them.
- New operational processes (scheduler runner, Outbox publisher loop, integration consumers) must actually run; without them expirations, reconciliation and notifications do not progress.
- Stripe test-mode credentials and webhook secrets exist only in environment configuration; live keys are rejected.

## Rejected alternatives

- **Shared database transaction across Orders/Inventory/Payments:** violates persistence ownership (ADR 002/004) and cannot include Stripe network calls.
- **Extending the reservation to Stripe's 30-minute minimum `expires_at`:** contradicts the agreed 15-minute hold; the session is expired explicitly at 15 minutes instead, with the races handled as decided above.
- **A separate Checkout bounded context now:** adds a fourth context solely to coordinate three others; `CheckoutAttempt` inside Orders keeps ownership of the order lifecycle local.
- **Reusing the RabbitMQ Inbox for Stripe webhooks:** envelope and identity assumptions do not fit provider events.
- **Treating redirect/synchronous responses as capture proof, or auto-failing unknown payments by elapsed time:** both can lose or duplicate money.
- **Laravel queued Jobs as the execution backbone:** no functional Laravel queue worker exists today; jobs without a verified runner would silently never execute.
