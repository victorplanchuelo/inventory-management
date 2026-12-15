# Guest Checkout and Payments

This document describes the Task008 guest-checkout design: one-time reservation, Stripe-hosted card payment, confirmation, cancellation, refunds, expirations, reconciliation, notifications and secure guest access.

ADR 006 records the approved coordination protocol. Contract detail that is still marked **proposed** below — in particular the line-replacement contract in section 7 — requires explicit approval in the Task008 documentation review before implementation. Proposed detail must not be read as implemented behaviour.

## 1. Ownership

| Concern | Owner |
|---|---|
| Order, lines, commercial snapshots, buyer snapshot | Orders |
| Checkout attempts and their use cases | Orders (no separate Checkout bounded context in Task008) |
| Stock and reservations, reservation-request identity, reservation expiry | Inventory |
| Payments, refunds, Stripe sessions/intents, verified provider-event registry | Payments (new bounded context) |
| Product prices (`product_prices`, seeded) | Orders in the MVP |

No context reads or writes another context's tables, repositories or aggregates. Cross-context calls use public application contracts of the owning context; cross-context facts use integration events through each producer's Outbox. No cross-context call is made while holding a database transaction or row lock open (sections 5 and 7).

## 2. Checkout attempt lifecycle

A `CheckoutAttempt` is an independent aggregate owned by Orders, linked to exactly one order. At most one attempt per order is non-terminal (enforced under the order row lock and by the persistence design). Finished attempts are preserved as history.

The attempt separates three concerns that must not be conflated:

- **Financial state** — what is known about the provider payment.
- **Confirmation state** — whether Orders has confirmed the order. This belongs to the `Order` lifecycle; the attempt only records that confirmation succeeded after it happens.
- **Reservation state** — what Orders knows about the Inventory hold linked to the attempt.

### 2.1 Attempt states

| State | Financial meaning | Confirmation meaning |
|---|---|---|
| `AwaitingPayment` | No verified capture yet; outcome not in doubt | Not confirmable |
| `PaymentUnknown` | Provider outcome unknown (timeout/connection/ambiguous creation) | Not confirmable; new attempts blocked |
| `Captured` | Capture **verified** from authoritative provider state | **Pending**: the order is not yet confirmed; recovery retries confirmation (section 5) |
| `Releasing` | Closing in progress: terminal outcome decided, but the reservation release outcome is not yet known and/or a required refund has not been initiated | Not confirmable |
| `Succeeded` | Captured | Terminal: reached only in the same Orders transaction that confirms the order |
| `Failed` | Terminal: payment definitively failed, reservation could not be made, or a capture cannot lead to confirmation (refund referenced) | Terminal without confirmation |
| `Expired` | Terminal: business deadline elapsed without verified capture | Terminal without confirmation |

`Captured` is a recoverable, non-terminal state: an interrupted confirmation leaves the attempt in `Captured`, never silently `Succeeded`. `Succeeded`, `Failed` and `Expired` are entered only when `reservationState` is known (section 2.2).

Transitions (summary):

- `AwaitingPayment -> PaymentUnknown` on any provider timeout/ambiguous outcome.
- `AwaitingPayment|PaymentUnknown -> Captured` on verified capture.
- `Captured -> Succeeded` only via the confirmation transaction (section 5).
- `Captured -> Releasing` when confirmation becomes impossible (reservation invalid, order cancelled/expired): initiates the refund and the release.
- `AwaitingPayment|PaymentUnknown -> Releasing` when closing (definitive failure, deadline, cancellation); `Releasing -> Failed|Expired` once the release outcome is known and any required refund is initiated.
- A capture verified after `Failed`/`Expired` (late capture) does not reopen the attempt: Payments records it, a full refund is initiated, and the buyer is notified (sections 4 and 6).

### 2.2 Reservation tracking inside the attempt

`reservationState`: `None -> Active -> ReleasePending -> Released`, or `Active -> ConfirmedHold` on success.

- `Active`: Inventory confirmed the hold for this attempt.
- `ReleasePending`: a release has been requested but its outcome is unknown (timeout/ambiguous). Retrying the idempotent Inventory release resolves it.
- `Released`: Inventory has confirmed the stock is available again.
- `ConfirmedHold`: the order is confirmed; the hold no longer expires and stock remains allocated to the order (section 3.1).

Orders records the state it has **verified**; it never infers release from the mere intention to release.

### 2.3 Eligibility (Orders-local knowledge only)

Line modification (section 7) and starting a new attempt are governed exclusively by Orders-owned state:

- No attempt of the order is in `AwaitingPayment`, `PaymentUnknown`, `Captured` or `Releasing`.
- No attempt of the order has `reservationState` in `Active` or `ReleasePending`.

An unknown release outcome therefore blocks line changes and new attempts until reconciliation of the release resolves it. Determining eligibility never queries Inventory.

### 2.4 Stored attempt data

Attempt identifier, order identifier, reservation request identifier and per-line reservation identifiers, provider references (Checkout Session, PaymentIntent), locally persisted provider idempotency keys, the immutable snapshot copied from the order at attempt creation (section 7/10), deadlines, reconciliation scheduling state (attempts made, next attempt instant, unknown-since instant), failure reason where applicable, late-capture/refund references where applicable, and timestamps. Stripe metadata and `client_reference_id` carry the attempt identifier for support correlation; recovery never assumes lookup by `client_reference_id` alone (section 6).

## 3. Reservation contract (Inventory)

- The caller supplies `reservationRequestId` and one deterministic `reservationId` per line. Inventory persists the request identity, a parameter fingerprint and the original outcome (reservation identifiers or failure detail) atomically with the reservations.
- Replaying the same identity with the same fingerprint returns the original outcome and creates nothing new.
- Reusing the identity with a different fingerprint is a conflict error.
- If any line cannot be reserved — unknown product or insufficient available quantity — **all** such lines are reported together; no partial reservation is persisted.
- Release is idempotent: releasing an already-released reservation succeeds without effect. Releasing an unknown reservation identifier is an error.
- Batch release by reservation request is an Inventory-owned operation so a multi-line hold is released atomically.
- Every non-confirmed reservation carries `expiresAt` (default 15 minutes, configurable). An expired reservation is not valid for confirmation and its stock is made available again by the expiry process.
- Inventory answers authoritatively whether a reservation request is still active/valid and can atomically confirm a hold (section 5); the Orders availability projection is never used for these decisions.

### 3.1 Reservations of confirmed orders

On confirmation the reservation is **not consumed**: the goods have not been picked or shipped (fulfillment is out of scope), so `onHand` must not decrease. Confirming transforms the hold instead: Inventory clears its expiry (`reservationState = ConfirmedHold` in Orders tracking) and the stock remains allocated (`reserved`) to the confirmed order.

- The normal 15-minute expiry never releases a `ConfirmedHold`.
- Cancelling a confirmed order later releases the hold through the same idempotent release contract; counters return the units to available exactly once.
- When fulfillment exists in the future it may consume confirmed holds at shipment time; that is outside Task008.

## 4. Payment flow, the 15-minute deadline and expiry races

Two different Stripe-related instants must not be confused:

- **Stripe `expires_at`** of the Checkout Session: Stripe requires at least **30 minutes** (and at most 24 hours) after session creation.
- **Business deadline**: **15 minutes** from attempt creation, aligned with the reservation hold. The business deadline is enforced by StockFlow, not by expecting the session to lapse by itself.

Flow:

1. Orders reserves stock (section 3). On failure it reports every unavailable product and does not start payment; the attempt ends `Failed` (no reservation held).
2. Payments creates a Stripe-hosted Checkout Session (cards only, automatic capture, test mode) for the attempt's snapshotted total, with `expires_at >= 30 minutes` per Stripe's minimum. Creation happens outside any database transaction, with a locally persisted idempotency key reused on retries. A timeout leaves the attempt `PaymentUnknown` — a second session is never created blindly (section 6).
3. At the 15-minute business deadline, the expiry process requests Stripe to expire the still-open session and resolves the race by authoritative provider state:

| Expire-request outcome | Authoritative check | Result |
|---|---|---|
| Session confirmed `expired`, PaymentIntent not succeeded | Retrieve session/PI | Enter `Releasing`; attempt becomes `Expired` only when the release outcome is known |
| Session `complete` / not expirable | Retrieve session/PI | Treat as capture candidate: verified capture → `Captured` (section 5); otherwise `PaymentUnknown` |
| Timeout, connection error or any unknown result | **None inferred** | Attempt → `PaymentUnknown`; **the reservation is never released and the attempt never closed on the basis of an unknown expire result**. The hold lapses only by Inventory's own `expiresAt` rule; a capture confirmed afterwards cannot confirm and is refunded (section 6) |
| Webhook capture arrives concurrently | Payments state machine serializes by provider object state | If capture is verified before release executes, closing aborts to `Captured`; if release already executed, the capture takes the refund path |

Before any expiry-driven release is executed, the closer re-reads the authoritative Payments state. The residual race (capture verified between that check and the Inventory release) is resolved financially: the payment is refunded in full and the buyer notified; the order is never confirmed on a released reservation.

**Orders-side `Expired` decision (B42/B49).** When Orders writes the terminal `Expired`, it first locks the attempt row, reads its own database clock **after** the lock in a separate statement (`decision_time`), and keeps `reservation_deadline <= decision_time` inside the conditional update together with the status/lease guards. The lock is held until commit, so the tuple cannot change between the clock read and the write, and the deadline check is never evaluated at the start of a statement that waited for the lock.

## 5. Confirmation rule and procedure

An order transitions `Pending -> Confirmed` only inside Orders when the payment is verified captured, the attempt is in `Captured`, and the reservation is confirmed valid by Inventory.

Procedure (no cross-context call while holding Orders locks):

1. Payments has durably recorded verified capture; the attempt is in `Captured`.
2. Orders asks Inventory to confirm the hold: `ConfirmReservationHold(requestId)` atomically checks the hold is `Active` and unexpired and clears its expiry. If the hold is invalid, confirmation is impossible → `Releasing` with refund (section 4).
3. In one Orders transaction: lock order and attempt, re-check order still `Pending` (not cancelled/expired) and attempt still `Captured`, confirm the order, move the attempt to `Succeeded` (`ConfirmedHold`), and commit the Outbox record and notification intent together.
4. Recovery: interrupted attempts remain in `Captured` and the confirmation sweep retries steps 2–3; a lost race against cancellation/expiry takes the refund path instead.

If confirmation loses a race against cancellation or order expiry, the order stays/becomes `Cancelled` and the captured payment is refunded in full (section 8).

## 6. Unknown payments: the three recovery mechanisms

Recovery of a Checkout Session whose creation outcome is unknown uses, in order:

1. **Idempotent re-creation within Stripe's key window.** Retry session creation with the same locally persisted idempotency key and identical parameters; Stripe returns the originally created session. Keys are retained by Stripe for at least 24 hours and are **not** permanent storage.
2. **Retrieval by known identifiers.** Once the Checkout Session or PaymentIntent identifier is known (initial response, webhook, or later retrieval), read them directly. The Sessions list API does not filter by `client_reference_id` or metadata, so this mechanism never assumes such a lookup.
3. **Bounded list scan as last resort.** List sessions by `created` window around the attempt's creation and match `client_reference_id`/metadata locally across pages. This is a recovery aid, not a guarantee.

If the session still cannot be resolved after the idempotency window, the case goes to operational review with an alert. **A new session is never created blindly after losing the idempotency window while the previous outcome is unresolved.**

Refunds additionally support listing by `payment_intent`, matched to the locally persisted refund identifier stored in metadata.

Progressive reconciliation persists its schedule (`nextReconciliationAt`, attempt count): about every minute initially, then every five minutes, then every fifteen minutes, driven by due database records so it resumes after downtime. A timeout is never a definitive failure. Confirmed absence of payment ends the attempt (`Failed` via `Releasing`); confirmed capture continues at section 5. After 24 hours unknown, the case requires operational review and is never auto-marked `Failed`.

Refunds: `Pending -> Processing -> Succeeded|Failed`, one local idempotency key per refund linked to the original payment, retried without creating a second refund. A timeout is `Processing`/unknown, never a definitive failure. Definitive failure alerts operational review. Money counts as returned only on provider confirmation.

## 7. Order-line modification — proposed contract (pending approval)

> **Status of this section: proposed implementation detail for documentation review.** The policy itself (a `Pending` order without an active attempt or live reservations may change lines; an active attempt locks them; `Confirmed`/`Cancelled` never change; prices always come from the backend price source) is agreed in ADR 006 §7. The contract, mechanism and guarantees below are the proposal submitted for approval and must not be implemented until approved.

### 7.1 Proposed operation

A single atomic replacement operation, not three separate add/remove/update operations:

- Application service `ReplaceOrderLines` in Orders: `replace(orderId, lines: list<{productId, quantity}>): OrderResponse`.
- Proposed HTTP contract: `PUT /orders/{orderId}/lines` with the complete desired line set; response `200` with the order representation including line price snapshots and totals.
- The service consolidates duplicates exactly like order creation, validates positivity and `Quantity::MAX`, resolves every product's current price, and rejects the whole change if any product has no price.

Rationale for one replacement operation over separate endpoints: a complete desired state validates in one pass, cannot leave a half-edited order, and makes the concurrency rule below binary (either the previous state or the replacement state is what a checkout copies).

### 7.2 Proposed concurrency guarantees

- **G1 — Single serialization point and re-check under the lock.** `ReplaceOrderLines` and checkout-start must serialize on the **same exclusive lock on the `orders` row** (`SELECT ... FOR UPDATE` via the repository's `searchForUpdate`), acquired as the first statement of their write transaction and held until commit. Both must **re-read and re-evaluate eligibility after acquiring the lock**: order status, the attempt set, and each attempt's `reservationState` (section 2.3), plus the line revision and snapshots. The reservation state used for eligibility checks is the Orders-owned, persisted reservation state recorded on each `CheckoutAttempt`; it is **not** obtained through a synchronous Inventory query while holding the Orders transaction or row lock. Any eligibility check performed before the lock is only an early rejection and is never authoritative. Checkout-start inserts the attempt, copies the line snapshot and freezes the snapshot total inside that same locked transaction; replacement replaces line rows, snapshots, total and revision in its own locked transaction. Because both transactions contend for the same lock, they are totally ordered: either the replacement commits first and the checkout snapshot includes the new lines, or checkout commits first and the replacement observes the non-terminal attempt and is rejected with `409 active_checkout_attempt`. No interleaving can produce a snapshot that mixes line revisions or a replacement accepted after the attempt became non-terminal.
- **G2 — Eligibility from Orders-owned state only.** Inside that lock, replacement succeeds only if the order is `Pending` and Orders' own attempt records show no non-terminal attempt and no attempt with `reservationState` in `Active` or `ReleasePending` (section 2.3). The replacement transaction performs **no Inventory call** and holds no lock across contexts. Release outcomes are learned asynchronously through the attempt-closing process using Inventory's idempotent release contract, invoked outside the replacement transaction, and recorded in Orders only once the outcome is verified. An unknown release outcome (`Releasing`/`ReleasePending`) blocks modification.
- **G3 — Immutable attempt snapshot.** Checkout-start copies the order's current consolidated lines, per-line unit price + currency, line total, total and line revision into the attempt (its own rows) without reading `product_prices`; it validates completeness, total/currency equality and arithmetic consistency (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, one currency across lines and total) before commit and, if they do not match, aborts before calling Inventory. From that moment the attempt operates exclusively on its snapshot. Replacement is impossible while the attempt is non-terminal or its reservation is not known-released, so no in-flight attempt can observe a newer revision.
- **G4 — Pricing instants (see section 10).** Prices are resolved from `product_prices` at order creation and at each line replacement, and stored as snapshots on the order. Checkout-start **copies the order's existing snapshots without repricing**; the charged amount is the attempt snapshot total, frozen at attempt creation.
- **G5 — Atomicity.** Line rows, snapshots, totals and timestamps change in the same Orders transaction as the revision bump; a failure anywhere (unknown price, validation, conflict) persists nothing.
- **G6 — Replay safety.** Repeating the same replacement payload while prices are unchanged returns the current order without a revision bump; the operation is naturally idempotent as a desired-state replacement.
- **Errors (proposed):** `404 order_not_found`; `409 invalid_order_transition` (not `Pending`); `409 active_checkout_attempt` (lines locked by an attempt or an unresolved release); `422 order_validation_failed`; `422` for products without a price, listing them.

### 7.3 Proposed impact on Task007 contracts

- `Order` gains a governed `replaceLines` behaviour (lines cease to be immutable in the narrow window defined by the policy); `OrderLine` gains unit-price, currency and line-total snapshot fields; consolidation semantics are reused.
- `MySqlOrderRepository::save()` currently persists status only. Line replacement requires an explicit persistence path (new `saveLines` contract or an extended save) that replaces line rows and totals atomically; the status-only `save()` contract used by cancellation must not silently drop line changes.
- `OrderResponse`, `OrderCreatedDomainEvent` payload, `CreateOrderRequest` validation and `GET /orders/{orderId}` gain price/total fields; existing Task007 tests covering immutability and status-only save are superseded by new acceptance criteria, not silently deleted.
- New migrations: line snapshot columns (unit price, currency, line total), order totals/currency and line revision, buyer snapshot storage, attempt persistence and the attempt's derived commercial snapshot.

### 7.4 Proposed verification of the G1 serialization guarantee

Approving G1 requires executable evidence, not only a code review:

- Integration tests on real MySQL with **two independent connections**, extending the Task007 concurrency pattern (`pcntl_fork`, `DB::purge()` and reconnect in the child, contention proven through `performance_schema.data_lock_waits`).
- **Ordering A:** the replacement transaction holds the `orders` row lock first; checkout-start blocks on that lock and, after the replacement commits, copies the replaced lines and totals into the attempt.
- **Ordering B:** checkout-start holds the lock first; the replacement blocks and, after checkout commits, is rejected with `409 active_checkout_attempt` based on the post-lock re-check.
- **Non-authoritative pre-check:** a replacement that passes its pre-lock eligibility read but loses the race must still be rejected when the post-lock re-check observes the committed attempt.
- The tests must demonstrate real MySQL lock contention (observed lock wait), not merely sequential execution, and must assert that neither interleaving leaves partial line, snapshot or attempt state.

These tests belong to the proposed contract: they are required for its approval but must not be implemented before the contract itself is approved.

## 8. Cancellation, compensations and notifications

### 8.1 When an order counts as cancelled

An order is considered `Cancelled` at the moment the Orders transaction commits the status change together with its Outbox record and compensation/notification intents. From that instant the order is terminal (`Cancelled`) regardless of pending compensations.

Compensations remain **open operations** after cancellation:

- Reservation release continues through the attempt's `Releasing` state until Inventory's outcome is known (`reservationState = Released`).
- A required refund continues in Payments (`Pending`/`Processing`, reconciled per section 6) until Stripe confirms it or it definitively fails into operational review.

API reads therefore show `Cancelled` immediately after commit while release/refund may still be in progress; a repeated cancellation is an idempotent no-op that never re-triggers effects.

**Stripe unavailability never blocks cancellation.** The cancellation transaction does not call Stripe; refund creation is attempted after commit by the normal refund process, and a Stripe outage merely leaves the refund pending/reconciling.

The same commit-point rule applies to order-inactivity expiry (section 8.3) and to the capture race: if capture is verified around cancellation, the order never becomes `Confirmed`; the refund path owns the money.

### 8.2 Notifications: at-least-once semantics

E-mail delivery is **at-least-once**, never exactly-once. The intent to notify is persisted by the owning context in the same transaction as the business fact, with a unique idempotency key, recipient/payload snapshots, state, attempts and scheduling fields.

Intent states: `Pending -> Claimed -> Sent`, and `Claimed -> Pending` on retryable failure or stale claim. Sending is claimed by one sweeper at a time (conditional claim with a claim token and a lease; a crashed claimer leaves the intent recoverable once the lease expires). Marking `Sent` requires holding the claim token.

**Uncertainty window (explicit):** between the SMTP server accepting a message and the sweeper committing the `Sent` mark, a crash loses that knowledge. Recovery resends the intent, so the buyer **may receive the same e-mail twice in that window**. This is accepted: every notification carries stable references (order reference, refund reference) so a duplicate is recognizable and harmless. No mechanism in this design claims exactly-once e-mail delivery, and no sent-then-crashed attempt is treated as proof of non-delivery.

Recovery: failed/stale intents return to `Pending` with backoff and are resent by later sweeps; `Sent` intents are never resent. Notification failures never interrupt payments, confirmations, cancellations or refunds.

Notification triggers: one confirmation e-mail when Orders confirms (order reference, confirmation date, lines, quantities, prices, total, currency, shipping snapshot, secure link) — no separate “payment received” e-mail — plus definitive payment failure, checkout expiry, cancellation, refund outcome and secure-link issuance. Transient errors and still-unknown payments send nothing.

### 8.3 Expirations and periodic execution

- **Order inactivity (24 h, configurable):** the deadline is stored on the order and renewed only by attempt creation. The expiry sweep moves due `Pending` orders to `Cancelled` (section 8.1), releases attempt reservations idempotently and expires/cancels pending payment sessions. A `Confirmed` order is never expired by inactivity. With an unknown payment, the financial case stays open (sections 4 and 6).
- **Execution:** Laravel Scheduler triggers thin console commands; application use cases (expire attempts/orders, reconcile payments/refunds, send notifications, publish Outbox) are Laravel-independent. Supervisor/Docker run the scheduler and the Outbox publisher/consumer processes. No Laravel queued Jobs are introduced unless a real worker is implemented and verified first. All due-work selection reads deadline columns, so work missed during downtime is recovered.
- **Cross-context events** keep using the transactional Outbox: Inventory reservation/release facts already exist; Payments publishes payment/refund facts; Orders publishes order facts (confirmation, cancellation) once its producer is wired. Consumers use Inbox plus state guards; no `aggregateVersion` is introduced (OD-002 remains open).

## 9. Buyer snapshot and secure access (API-only in the MVP)

- The guest buyer provides name, surnames, e-mail, phone and full shipping address (country, region/province, city, postal code, street, number, floor and remaining fields). The data is stored as an order snapshot at creation. Billing address equals shipping address in the MVP; no accounts or passwords exist.
- **No HTML access page exists in the MVP** (there is no frontend). The e-mailed link points to an **API endpoint** that returns the order representation as JSON when presented with a valid token; browsers will display JSON. A future frontend/fulfillment page may reuse the same token endpoint.
- The token is cryptographically random; only its hash is stored. The link is reusable until expiry (90 days from issuance, configurable; future fulfillment may extend to delivery + 30 days). Issuing a new link revokes the previous token. The order identifier alone never grants access.
- Token hygiene: the raw token appears only in the e-mail; it is never logged, persisted or placed in event payloads. The token travels in the URL path (not a query string) and the access response sets `Referer-Policy: no-referrer` and `Cache-Control: no-store`, so it does not leak via referers of subsequently loaded resources or caches.
- Rotation requests are answered uniformly without revealing whether an order exists, to prevent enumeration.

## 10. Prices and snapshot policy

Policy (justification follows): **the charged price is always the snapshot stored on the order; checkout never reprices.**

**Terminology (B47-B-1).** *Capture* means reading `product_prices` and computing/storing the order's commercial snapshot; it happens only at order creation and each explicit line replacement. *Copy* means duplicating that order snapshot into the attempt without reading prices. The order is the sole capture point; the attempt copy is a derived, immutable payment record, not a second price source. Payments consumes only the attempt total, and Inventory never receives prices.

- `product_prices` (Orders-owned, seeded, no admin endpoint): product reference, unit amount in minor units (`amount_cents`), `EUR` currency column kept for extensibility.
- Snapshots are taken at exactly two instants: **order creation** and **each line replacement**. At those instants every line stores `unit_price_cents` + currency + line total, and the order stores its total + currency + the line revision, all computed in the backend.
- **Checkout-start copies the order's existing snapshots into the attempt unchanged** (section 7, G4): the attempt's lines, unit prices, line totals, total and line revision are byte-identical to the order's at that revision. The Stripe amount comes only from that persisted attempt total.
- If `product_prices` changes **after** order creation, existing orders keep their snapshots and are charged exactly them; the new price applies only to orders created or lines replaced afterwards. The buyer always sees — in order responses and in the confirmation e-mail — the snapshot prices actually charged.
- Justification: the price shown for an order must be the price charged. Repricing at checkout would charge a different total than the one presented, and repricing at payment time would make the amount depend on unrelated timing. Snapshot-at-creation/replacement gives one stable, auditable commercial record per order revision, while price changes remain effective immediately for new business. (A product without a price cannot be created/replaced/checked out and is reported explicitly with `422`.)

## 11. Webhooks

Payments exposes a public webhook endpoint. Authenticity is verified with the raw body and signing secret before anything is recorded; invalid signatures are rejected without effects. Verified events are persisted in a Payments-owned registry (`provider_event_id` unique, type, payload, received/processed timestamps, outcome) and applied through the same idempotent processing used by reconciliation, in one Payments transaction with their local effects. Duplicate deliveries are acknowledged without repeating effects. Stripe may also deliver distinct events for the same object; processing keys on provider object identity plus state guards, not only on event identity.

## 12. Deployment prerequisites

- Environment-only Stripe test credentials and webhook secret; live-mode keys are rejected at boot/application level.
- Supervisor programs for the scheduler, the Outbox publisher loop and integration consumers; the documented one-shot publish command is driven periodically.
- Configuration for: reservation TTL (15m), order inactivity (24h), unknown-payment review threshold (24h), reconciliation cadence, token lifetime (90d), currency (`EUR`).
