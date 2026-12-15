# ADR 006 — Guest Checkout Coordination, Payments and Cross-Context Consistency

- **Status:** Accepted for the coordination protocol and the commercial-snapshot policy (B47-B-1); the line-replacement contract detail recorded in the Task008 specification remains **proposed pending explicit approval**
- **Date:** 2026-12-10
- **Resolves:** OD-001 and OD-006
- **Related:** ADR 002, ADR 003, ADR 004, ADR 005; Task008

## Context

Task007 delivered Orders creation, retrieval and cancellation without confirmation. Inventory (Task006) can reserve stock atomically in its own transaction, but its batch contract generates reservation identifiers internally, is not idempotent across retries, does not release idempotently and has no reservation expiry. No Payments context, checkout attempt, price snapshot, guest buyer snapshot, secure guest access, durable notification or Stripe integration exists.

Task008 adds a complete guest checkout: atomic reservation with a 15-minute hold, Stripe-hosted card payment with automatic capture, order confirmation only after verified capture and a still-valid reservation, cancellations, refunds, order-inactivity expiry after 24 hours, progressive payment reconciliation, and buyer notifications.

The following decisions were functionally agreed and are recorded here. Implementation detail that is not yet approved is marked as proposed in the Task008 specification and must not be treated as decided until its documentation review is approved.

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

### 3. Reservation request identity (resolves OD-006)

The Inventory batch-reservation contract must become safe to retry across processes:

- The caller supplies a `reservationRequestId` and deterministic per-line `reservationId` values.
- Inventory persists the request identity, a fingerprint of its parameters and the resulting reservation identifiers/outcome atomically with the reservation.
- Repeating the same request identity with the same parameters returns the original outcome without creating new reservations.
- Reusing the same identity with different parameters is a conflict error.
- Release is idempotent: releasing an already-released reservation succeeds without effect; an unknown reservation identifier is an error.
- Inventory reports **all** lines that cannot be reserved (unknown product or insufficient available quantity), not only the first failure.
- Reservations carry an expiry (15 minutes by default, configurable). Expiry is authoritative in Inventory state; an expired reservation cannot confirm an order.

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

### 7. Order-line modification (policy decided; contract detail proposed)

The Task007 immutability rule evolves as follows (agreed policy):

- A `Pending` order may change its products and quantities only while it has no active checkout attempt and no live inventory reservations.
- Starting a checkout locks the lines: while an attempt is active, lines cannot change.
- When the attempt ends (`Failed`/`Expired`) and reservations are released, lines may change again while the order remains `Pending`.
- `Confirmed` and `Cancelled` orders never allow line changes.
- Prices are always recalculated server-side from the current price source; client-sent prices or totals are never authoritative.

The **exact application/HTTP contract and its concurrency mechanism are proposed in the Task008 specification and are not approved by this ADR**. They require explicit documentation review approval before implementation. Any acceptable contract must, at minimum, serialize line replacement and checkout-start on the **same order-row lock** and re-evaluate eligibility after acquiring that lock; the proposed mechanism and its verification are in `docs/architecture/guest-checkout-and-payments.md` §7.2 (G1) and §7.4.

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
