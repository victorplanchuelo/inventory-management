# Task 008 — Guest Checkout, Payments and Order Confirmation

**Status:** Proposed — pending approval. Block 01 has a v14 design review in `docs/tasks/008-bloque-01-coordination-design-review.md`; neither the review nor this task is approved or closed.

**Bounded contexts:** Orders (checkout attempts, prices, buyer snapshot, notification intents), Inventory (reservation identity and expiry), Payments (new: payments, refunds, Stripe provider events)

**Phase:** Guest checkout with inventory reservation, Stripe payments, confirmation, cancellation, refunds, expirations, reconciliation and notifications

## 1. Objective

Implement a complete guest-checkout flow for orders: atomic inventory reservation, Stripe-hosted card payment (test mode), order confirmation only after verified capture with a still-valid reservation, idempotent cancellation and refunds, order/attempt expirations, progressive reconciliation of unknown payment outcomes, durable buyer notifications and secure token-based order access.

Task007 is complete and verified. This task evolves its contracts only where this specification states (confirmed-order cancellation, line modification policy, price snapshots); it does not reimplement existing Orders or Inventory behaviour.

## 2. Agreed decisions

The following were agreed before this specification and recorded in ADR 006:

- Modular monolith, DDD and hexagonal architecture; no microservices, Redis, Event Sourcing or frontend; no new dependency without the justification recorded in §10.
- Cross-context coordination by synchronous application contracts plus Outbox/RabbitMQ facts; no shared transactions; no RabbitMQ or Stripe network calls inside business transactions.
- Checkout lives in Orders as the independent `CheckoutAttempt` aggregate; Payments is a new bounded context owning `Payment` and `Refund`.
- Reservation hold: 15 minutes (configurable). Order inactivity: 24 hours (configurable). Unknown payment: operational review after 24 hours, never auto-failed.
- Stripe Checkout (hosted, cards only, automatic capture, **test mode only**). Only verified capture confirms an order.
- Idempotent reservation requests (OD-006 resolved by ADR 006), full per-line failure reporting, idempotent release.
- Prices owned by Orders (`product_prices`, seeded, EUR minor units), snapshotted per line with a backend-computed total.
- Guest buyer snapshot on the order; secure access by hashed, expiring, rotatable token; billing address equals shipping address.
- Durable notification intents with idempotency keys; Laravel Mail adapter (Mailpit locally); no Notifications bounded context.
- Scheduler triggers thin console commands; Supervisor/Docker run the required processes; no Laravel queued Jobs until a real worker exists and is verified.
- No `aggregateVersion` introduction (OD-002 remains open).

Decisions approved during the Block 01 review (v12–v13), binding on this specification even though the review itself is not yet approved:

- **Release reason (B46):** `inventory.stock_released` v1 accepts an **optional** `reason` field for backward compatibility, but every new event **must** carry `reason=effectiveReleaseReason` (`expired`, `deadline`, `cancelled`, `incident`, `explicit`, `integrity`). The reason is persisted before the event is built and published. Historical events without `reason` mean **unknown** and must not be inferred from the reservation state. There is no separate expiration event. Not implemented yet.
- **Commercial snapshot and checkout enablement (B47-B, B47-B-1):** Block 01 does not enable real checkout or create usable commercial attempts without a snapshot. Orders captures the commercial snapshot only at order creation and each explicit line replacement (lines/product, quantity, unit price, currency, line totals and total). Block 02 makes the attempt copy that order snapshot and line revision in its initial creation transaction, without reading `product_prices` or repricing, and validates completeness, equality and arithmetic consistency (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, one currency across lines and total) before commit; if the snapshot is missing or inconsistent, checkout is rejected before calling Inventory. Backfilling with current prices is forbidden. Price changes never rewrite existing order or attempt snapshots.
- **Failover (B50-A):** accepted as a **residual operational risk**, without application-level fencing, primary generation, epoch or clock ID. The design assumes a single authoritative primary per context, promotion with the previous primary fenced by the platform/operator, replication preserving confirmed reservations, UTC/NTP-slew clocks with anomaly detection, external detection, invalidation of pending absence evidence and rereading in the current primary. Orders cannot automatically detect or invalidate stale evidence; tests for failover/clock steps are operational drills, not technical guarantees.
- **Attempt alerts (B51):** `stale` means no relevant progress across successive observations; `warning` and `critical` are anchored to `reservation_deadline + 5` and `+15` minutes and are independent of `updated_at` and `stale`. None of them terminalizes an attempt, releases a hold or replaces the absence/release evidence. `updated_at` changes only on relevant state/evidence, not on claims, leases or backoff; `reservation_attempt_count` keeps its meaning of real Inventory calls and is not incremented by claims. The concrete sample/deduplication platform is still an operational decision.

Earlier Block 01 decisions remain consolidated and are not reopened: **attempt-first** (the attempt and its coordination snapshot are created under the `orders` row lock before calling Inventory, correcting FR-16's ordering), Inventory request identity and replay, `None`/`Released` semantics, and the Orders-owned absolute deadline. No Inventory call occurs while holding Orders locks.

## 3. Scope

### In scope

- `CheckoutAttempt` aggregate and lifecycle in Orders, single active attempt per order, attempt history.
- Inventory reservation-contract evolution: request identity and replay semantics, deterministic reservation identifiers, all-lines failure reporting, idempotent (batch) release, reservation expiry and authoritative validity checks.
- Payments bounded context: `Payment` and `Refund` aggregates, Stripe Checkout Session creation/expiry/retrieval behind an application port, capture verification, refunds, progressive reconciliation of unknown outcomes, verified webhook ingestion with a Payments-owned provider-event registry.
- Order confirmation requiring verified capture and a valid reservation; cancellation of `Pending` and `Confirmed` orders with coordinated release/refund; capture-vs-cancellation race resolution (never confirm a cancelled order; refund instead).
- Order inactivity expiry (24 h) and attempt expiry (15 min) with the three-clock separation of ADR 006 §4.
- `product_prices` seeding and price reads behind an application contract; per-line unit price/currency snapshots and persisted totals; Stripe amount sourced only from persisted data.
- Guest buyer snapshot (name, surnames, e-mail, phone, full shipping address).
- Secure guest access: hashed random token, 90-day configurable lifetime, rotation revoking the previous token, identifier alone insufficient.
- Durable notification intents and sending (confirmation, definitive payment failure, checkout expiry, cancellation, refund outcome, secure-link issuance).
- Operational runners: scheduler-triggered sweeps for expirations, reconciliation, notification sending and Outbox publication, wired in Supervisor/Docker.
- Documentation updates listed in §12.

### Out of scope

- Accounts, passwords or user authentication; fulfillment (preparation, packing, shipping, tracking).
- Catalog, product descriptions, variants/SKU identity, promotions, coupons, discounts, taxes.
- Payment providers other than Stripe; non-card methods; live-mode keys or real payments.
- Price-administration endpoints; order listing/search/reporting; physical deletion of orders.
- PayPal/Redsys or provider abstraction beyond the Payments port needed for Stripe isolation.
- A Checkout or Notifications bounded context.
- Event Sourcing, a generic workflow engine, Redis, microservices, frontend.

## 4. Architectural context

- ADR 001 (modular monolith), ADR 002 as revised by ADR 006 (atomic Inventory reservation; cross-context coordination now decided), ADR 003 (Outbox/RabbitMQ), ADR 004 (integration contracts, synchronous operations, Inbox), ADR 005 (projections advisory).
- OD-001 and OD-006 are resolved by ADR 006. OD-002 remains open (no aggregate versions). OD-005 remains deferred (price ownership in Orders does not create a Catalog).
- Task003 (Outbox), Task004 (Inbox), Task005 (advisory availability projection), Task006 (atomic batch reservation and Inventory events), Task007 (Orders MVP: lifecycle, immutable lines, status-only `save()`, confirmed-cancellation 409 — evolved by §8).

## 5. Research findings (verified in the repository)

- Orders: `Order::confirm()` exists but is unreachable; `OrderCanceller` rejects `Confirmed` (409); lines are immutable and `save()` persists status only; domain events are recorded but never published (no Orders Outbox wiring); no price, buyer, token, checkout or notification concepts exist.
- Inventory: batch reservation is atomic with deterministic locking and pre-generated reservation identifiers, but returns `void`, generates identifiers internally, is not idempotent across command retries, releases non-idempotently (`ReservationAlreadyReleasedException`), fails on the first insufficient line, and has no expiry.
- Shared: `TransactionalSession` retries only concurrency errors; the integration envelope supports optional `aggregateVersion`/correlation/causation but producers do not populate them; only `orders_inbox` exists; the Outbox producer allowlist has no `payments`.
- Platform: no Stripe SDK, keys, routes or webhook endpoint; Mailpit exists in `docker-compose.yml` but no Mailables exist; the Scheduler is configured in `routes/console.php` yet nothing runs it (`supervisord` runs only `artisan serve`); `QUEUE_CONNECTION=rabbitmq` is not a Laravel queue driver and no `ShouldQueue` job or worker exists; tests force `sync` queue and `array` mailer.
- Tests: real MySQL, `pcntl_fork` concurrency patterns with `performance_schema` lock observation, decorator-based fault injection, tracked cleanup without `RefreshDatabase` in integration bases.

## 6. Design and responsibilities

The architecture-level design (ownership, attempt/payment/refund lifecycles, the three clocks, the 15-minute Stripe expiry procedure, reconciliation, webhook registry, notification intents, runners and guest access) is specified in `docs/architecture/guest-checkout-and-payments.md` and ADR 006. This task does not duplicate those documents.

Domain responsibilities: `CheckoutAttempt` protects single-active-attempt, snapshot immutability and its state transitions; `Order` protects lifecycle transitions, snapshot totals and the line-replacement eligibility window; Inventory protects reservation-request identity, all-lines availability checks, idempotent release and expiry validity; Payments protects capture verification, unknown-outcome handling, refund uniqueness and provider-event deduplication.

Application responsibilities: starting/finishing attempts, reserving through Inventory's contract, creating/expiring Stripe sessions through Payments' port outside transactions, processing verified captures and webhooks idempotently, confirming orders, cancelling with compensation, expiring attempts/orders, reconciling payments/refunds, replacing order lines (§8) and sending notification intents. External calls never occur inside a transaction holding locks.

## 7. Public contracts (summary)

- HTTP: existing Orders endpoints evolve (buyer/checkout fields at creation per §8, line replacement, secure token access, checkout start, cancellation of confirmed orders); a Payments webhook endpoint; documented `application/problem+json` errors.
- Application: Inventory reservation/release contract evolution (§3 of the architecture document); Payments provider port; Orders price-read contract; notification port.
- Integration events: existing Inventory reservation/release facts, with `inventory.stock_released` evolving as approved in B46 (optional field in v1, mandatory `reason` in new events); new Payments payment/refund facts; Orders order confirmed/cancelled facts once its producer is wired. No aggregate versions.
- Persistence: Orders (attempts and attempt lines/snapshots, buyer snapshot, access token hash, notification intents, prices, line snapshots/totals), Inventory (reservation requests, persisted release reason, reservation expiry), Payments (payments, refunds, provider events). Each context keeps its own Outbox/Inbox where it publishes/consumes.

## 8. Evolutions of Task007 contracts (justified)

### 8.1 Cancelling a confirmed order

Task007 rejects cancelling `Confirmed` orders (409 `order_cancellation_requires_reservation_release`). Task008 supersedes this: cancellation of `Pending` and `Confirmed` orders coordinates reservation release and, when captured, a full refund. Races with capture are resolved by never confirming a cancelled order and refunding instead.

### 8.2 Line modification — proposed implementation contract (pending approval)

The agreed policy is in ADR 006 §7. The implementation contract below is **proposed and not yet approved**; it is recorded verbatim in `docs/architecture/guest-checkout-and-payments.md` §7 for documentation review, including guarantees G1–G6:

- one atomic full-replacement operation (`ReplaceOrderLines`, proposed `PUT /orders/{orderId}/lines`) instead of separate add/remove/update operations;
- serialization of replacement and checkout-start through the **same `orders` row lock**, with eligibility, line revision and snapshots re-read under the lock (G1), plus the verification evidence required in the architecture document §7.4;
- an immutable attempt snapshot (lines, unit prices, currency, line totals, total and line revision) copied from the order's snapshot at checkout-start without reading `product_prices` or repricing;
- server-side price recomputation on every replacement; client prices never authoritative;
- replay safety and the proposed error catalogue;
- required changes to `Order`, `OrderLine`, `MySqlOrderRepository` (explicit line-persistence path replacing today's status-only `save()` for this operation), mappers, `OrderResponse`, creation validation and Task007 tests.

The pending approval covers **only the line-replacement contract**: endpoint, concurrency guarantees, persistence path and modification rules. It does not affect or reopen B47-B-1: the order captures the commercial snapshot and the attempt copies it, as approved above. Until that line-replacement contract is explicitly approved, implementers must not choose it silently, and existing immutability tests remain the contract.

**Snapshot boundary (B47-B-1, resolved).** B47-B-1 is resolved in favour of option 1: **the order captures; the attempt copies**. Orders is the only context that reads `product_prices` and captures the commercial snapshot, at order creation and each explicit line replacement. Checkout-start copies the order's snapshot and `lineRevision` into the attempt without repricing and validates completeness and equality before commit; a missing or inconsistent snapshot aborts checkout before calling Inventory. In addition to equality with the order snapshot, the validation enforces arithmetic consistency: `lineTotal = quantity × unitPrice` for every line, `orderTotal = Σ lineTotal`, and the same currency on every line and on the order total. Any mismatch aborts before commit and before any Inventory call; nothing is corrected or recalculated. Payments uses only the attempt total, and Inventory never receives prices. This is not authorization to read current prices at checkout or to backfill an attempt. Legacy orders without a complete snapshot are not checkoutable; whether an explicit line replacement or a new order is required remains a Block 02 policy decision (§13).

### 8.3 Reservation release reason (B46, approved)

`inventory.stock_released` v1 evolves additively:

- `reason` is optional in the v1 schema so historical consumers keep working, but every **new** event must carry it.
- The value is the `effectiveReleaseReason` persisted by the closing transaction (`expired`, `deadline`, `cancelled`, `incident`, `explicit`, `integrity`), never the requested reason, the closing reason of Orders or a value derived from the reservation state.
- The reason is persisted **before** the event is built and published; replay or `ALREADY_RELEASED` does not republish or change it.
- A historical event without `reason` means **unknown**; it is not interpreted as expiration, explicit release or contract failure.
- No separate expiration event is introduced. A future version with `reason` required would require an explicit version-2 decision.
- Implementation is pending: domain event, primitives, mapper, `release_reason` persistence, event-catalog documentation, consumers and payload tests must change together.

### 8.4 Checkout enablement gate (B47-B and B47-B-1, approved)

Here, **Block 01** is the checkout↔reservation coordination slice reviewed in `docs/tasks/008-bloque-01-coordination-design-review.md`; **Block 02** is the subsequent commercial checkout/payments slice. The labels order implementation; they do not change scope.

Block 01 of the implementation does not enable real checkout. A commercial attempt is usable only with a complete order snapshot copied in its initial creation transaction. Block 02 must:

- add the snapshot columns additively without breaking attempt immutability;
- copy lines/product, quantity, unit price, currency, line totals, attempt total and line revision from the order's snapshot within the attempt's initial creation transaction, before the first commit and before calling Inventory;
- validate completeness, currency and total equality against the order snapshot, plus arithmetic consistency (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, one currency across lines and total); if the snapshot is missing or inconsistent, reject checkout before calling Inventory and never backfill from current prices;
- prove that an attempt cannot become payable without a snapshot and that a later price change does not alter the order or attempt snapshot;
- prove that checkout never reads `product_prices` and that a new attempt after a failure copies the same order snapshot unless lines were explicitly replaced;
- define, as a Block 02 policy, whether legacy orders without a snapshot may be recovered through an explicit line replacement or require a new order; automatic backfill is forbidden in both cases;
- verify that Block 01 did not expose real checkout before these steps are complete.

No feature flag is invented here: if a flag is proposed, it requires checking whether an approved one already exists and an explicit decision. The gate is a deployment/review condition, not a new runtime component.

## 9. Testing strategy

**Execution status:** the T1–T4b v15.2 experimental battery has been executed and passed: 17/17 methods PASS, 470 assertions, 0 failures. T1–T4a are experimental raw-SQL probes (design evidence, not application integration tests). T4b is **EXECUTED** as an experimental probe (7/7 PASS) in the v15.2 battery; it does not validate the application and does not close Task008 or Block 01. Validation of the protocols through the real application implementation (HTTP and worker paths) remains pending. None of these categories approves Block 01 or closes Task008.

- Domain unit tests: attempt/payment/refund/line-replacement state machines and invariants, including illegal transitions.
- Application unit tests with fake ports: reservation replay/conflict, unknown payment handling, confirmation preconditions, cancellation compensation, expiry precedence, notification intent creation.
- Integration tests on real MySQL: atomic batch reservation with all-lines reporting; reservation-request replay and conflict; idempotent release; reservation expiry vs capture races; single-active-attempt enforcement; line replacement vs checkout-start serialization proven in both orderings with independent connections and observed MySQL lock waits (extending the Task007 concurrency pattern), including the non-authoritative pre-check case and the absence of partial state; capture-vs-cancel and capture-vs-expiry races; webhook duplicate delivery; reconciliation recovery after restart; notification intent recovery under at-least-once semantics (duplicates possible only in the SMTP-to-`Sent` window).
- Stable absence and temporal semantics (T1–T4a) and Orders-side post-lock guard (T4b): real MySQL/InnoDB, independent connections, real lock contention (not mocks or SQLite), isolated from production, observing `performance_schema.data_lock_waits` and the final state. **T1–T4a were executed in a separate phase as raw-SQL probes (`probe_*` tables), not as application integration tests.** T1 proves the absence read waits for an uncommitted insert of the same identity; T2 proves no valid hold appears after a stable absence; T3 proves that a lock-wait timeout does not produce a false absence or mutate state, while the application-level mapping to `UNKNOWN` remains pending implementation tests; T4a proves a lock wait crossing the deadline in Inventory produces `DEADLINE_PASSED`. Full T1–T4b battery: 17/17 PASS. T4b: 7/7 PASS (experimental probe); validation through the real application implementation remains pending. **If T1 fails under `READ COMMITTED`, stop the T1–T4a battery, record the result, connections and observed locks, review the locking design and present an explicit alternative strategy; do not adopt `REPEATABLE READ` or change `FOR SHARE`/`FOR UPDATE` without an express decision. If approved, rerun the full T1–T4a battery with that definitive configuration.** T4b is executed independently, does not depend on the absence-read isolation strategy and keeps its own acceptance criteria. Passing these tests as application integration tests is a condition for the stable-absence guarantee and the temporal semantics; T4b was executed in the v15.2 experimental battery (7/7 PASS) and its experimental design evidence is recorded, while its validation as an application integration test remains pending.
- Release-reason contract tests (B46): every new close emits `reason=effectiveReleaseReason`; replay/`ALREADY_RELEASED` does not republish or change it; a historical payload without `reason` is consumed as unknown; no separate expiration event; mapper payload JSON is exact.
- Alert tests (B51): `warning`/`critical` depend only on `reservation_deadline` and the Orders clock, not on `updated_at` or `stale`; `stale` requires successive identical samples over the window; claims/leases/backoff do not change `updated_at`; claims do not increment `reservation_attempt_count`; a null deadline on a non-terminal attempt is an integrity anomaly; no alert terminalizes or releases.
- Checkout-gate tests (B47-B/B47-B-1): no usable attempt without a complete order snapshot; checkout copies the order snapshot and line revision without reading `product_prices` or repricing; a later price change does not alter the order or attempt; missing or inconsistent snapshots abort before Inventory; no backfill from current prices; a new attempt after failure keeps the same snapshot unless lines are explicitly replaced.
- API tests: checkout start, secure access (valid, expired, revoked, identifier-only), line replacement acceptance/rejection window, confirmed cancellation, webhook signature failures, problem responses.
- Failover and clock-step drills (B50-A) are **operational simulations**, not technical tests: they must define procedure, expected evidence, owner and success criterion, and they demonstrate the operational response, not automatic detection by Orders.
- Existing suites must keep passing except the Task007 expectations explicitly superseded in §8, which are updated with justification.

## 10. Dependencies

- `stripe/stripe-php`, confined to Payments Infrastructure, is proposed and requires explicit approval (justification: typed API access and webhook signature verification; hand-rolled HMAC/HTTP would duplicate security-critical code). Test-mode keys only; live keys rejected.
- No other new dependency is proposed. Laravel Mail, Mailpit, RabbitMQ (`ext-amqp`), the existing Outbox/Inbox and MySQL are reused after inspection.

## 11. Acceptance criteria

- An order is created `Pending` with a buyer snapshot; its commercial snapshot (lines/product, quantity, unit price, currency, line totals, total and line revision) is captured at order creation and at each explicit line replacement (B47-B-1). Client-sent prices/totals are never authoritative, and a created snapshot is never repriced from current prices.
- Checkout copies the order's commercial snapshot and line revision without reading `product_prices` or repricing; completeness and total/currency equality are validated before commit, together with arithmetic consistency (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, one currency across lines and total); a missing or inconsistent snapshot aborts before calling Inventory and is never backfilled.
- Only one checkout attempt per order is active; a new attempt starts only after the previous ended `Failed`/`Expired` while the order remains active, and renews the order inactivity deadline. A new attempt keeps the same order snapshot unless lines were explicitly replaced.
- Reservation is atomic: insufficient stock for any line creates no reservation and starts no payment, and reports every unavailable product.
- The `Expired` terminal is written only after locking the attempt row and reading a post-lock `decision_time`; the conditional update keeps `reservation_deadline <= decision_time` and the tuple/lease guards, so a lock wait crossing the deadline produces the terminal on the first post-lock attempt and a changed status/lease produces no transition (B42/B49; T4b not executed).
- Every new `inventory.stock_released` event carries `reason=effectiveReleaseReason`; a historical event without `reason` is treated as unknown, and no separate expiration event is emitted (B46).
- Repeating a reservation request returns the original outcome; reusing its identity with different parameters conflicts; releasing twice is safe.
- Payment starts only after successful reservation; the charged amount equals the persisted total.
- The 15-minute procedure of ADR 006 §4 behaves correctly for expired, completed and unknown Stripe outcomes, including refunding a capture confirmed after the reservation ceased to be valid.
- An order is confirmed only with verified capture and a valid reservation; a cancelled order is never confirmed; a capture racing cancellation/expiry is refunded in full.
- Unknown payments reconcile progressively from durable state, block new attempts, and reach operational review after 24 hours without being auto-failed.
- Refunds are unique per payment, retried idempotently, and considered returned only on Stripe confirmation; definitive failures alert.
- Order inactivity expiry (24 h) cancels the order and releases reservations/sessions without closing an unknown financial case.
- Duplicate webhooks and repeated reconciliation repeat no effects; invalid webhook signatures have no effects.
- Line modification follows the policy: allowed only for `Pending` orders with no active attempt or live reservations, blocked during checkout, never for `Confirmed`/`Cancelled`, with prices recomputed server-side. (Contract detail: §8.2, proposed.)
- Buyer e-mails are sent at-least-once per notification intent (confirmation with the documented content, definitive payment failure, checkout expiry, cancellation, refund outcome, secure-link issuance); duplicates are possible only in the SMTP-to-`Sent` crash window; transient/unknown states send none; e-mail failures never interrupt business flows.
- Secure access works only with a valid, unexpired, unrevoked token; the order identifier alone yields nothing; raw tokens never reach logs or events.
- Expirations, reconciliation, notifications and Outbox publication progress after downtime without manual steps, via the configured runners.
- Real checkout is not enabled and no usable attempt is created without a complete copied snapshot; Block 02 rejects missing/inconsistent snapshots before Inventory, never reads current prices at checkout and never backfills (B47-B/B47-B-1).
- Non-terminal attempts are observable through separate `stale`, `warning` and `critical` signals; `warning`/`critical` are independent of `updated_at` and `stale`, and none of them terminalizes, releases a hold or replaces absence/release evidence (B51).
- The stable-absence guarantee is not claimed until the T1–T4a battery passes as application integration tests on real MySQL with the definitive isolation/locking strategy; the T1–T4a SQL probes are only experimental design evidence. T4b is **EXECUTED** as an experimental probe in the v15.2 battery (7/7 PASS), independent of the absence-read isolation strategy; its application integration validation remains pending. The post-lock `decision_time` protocol is specified and has experimental evidence, but it is not yet validated through the application.
- Failover is handled as an accepted residual operational risk with the assumptions and drills of B50-A; no fencing, primary generation, epoch or automatic detection from Orders is claimed.
- Full test suite, ECS and PHPStan pass without new baseline entries.

## 12. Documentation updates applied with this specification

- ADR 006 (new) and ADR 002 status note (superseded in part).
- `docs/architecture/guest-checkout-and-payments.md` (new).
- `docs/architecture/architecture.md`, `docs/architecture/domain-model.md`, `docs/architecture/orders-domain-and-lifecycle.md` (Task008 evolution note), `docs/project/product-overview.md`, `docs/project/requirements.md`, `docs/project/acceptance-criteria.md`.
- `docs/architecture/open-decisions.md` (OD-001/OD-006 decided by ADR 006; OD-002/OD-005 notes).
- `docs/README.md`, `docs/tasks/README.md` indexes.
- `docs/tasks/008-bloque-01-coordination-design-review.md` (v14 design review; proposed, not approved). This document records the B42/B49 post-lock `decision_time` revision and the T4b expectations, plus the B46/B47-B/B47-B-1/B50-A/B51 decisions but does not implement them; B47-B-1 and the supporting snapshot terminology are already reflected in the requirements, acceptance criteria, architecture and ADR, while B42/B49 and the B46/B50-A/B51 implementation remain pending as listed in the Block 01 review §7.

## 13. Risks and open decisions during planning

- The line-replacement contract detail (§8.2) is proposed, not approved.
- **B47-B-1 (resolved):** the order captures the commercial snapshot at creation and each explicit line replacement; the attempt copies it and its line revision without reading `product_prices` or repricing. Missing or inconsistent snapshots abort before Inventory. The decision, invariants and tests are recorded in the Block 01 review §5.5.
- **Legacy orders without a snapshot (Block 02 policy):** they are not checkoutable and are never backfilled with current prices. Whether an explicit line replacement may recover them or a new order is required remains pending for Block 02.
- **Stale price (accepted business risk):** an order can keep an older snapshot across chained attempts; no maximum age or automatic revalidation is introduced in the MVP. Only an explicit line replacement refreshes prices. Revisit this policy if business conditions require it.
- **T1–T4a (SQL probes) and T4b (experimental probe executed, 7/7 PASS):** the stable-absence guarantee and the temporal semantics of the deadline checks are specified. T1–T4a were executed as raw-SQL probes against `probe_*` tables and real InnoDB lock waits; they are experimental design evidence, **not application integration tests**, and do not validate adapters or the application-level `UNKNOWN` mapping. T4b reads `decision_time` after the lock in an independent statement; the `UPDATE` uses `reservation_deadline <= :decision_time` plus the tuple/lease guards; the five negative controls (N1–N5) produce no undue expiration. Validation through the real application implementation (HTTP and worker paths) remains pending. If T1 fails under `READ COMMITTED`, the T1–T4a battery is stopped and an alternative isolation/locking strategy requires an express decision before any rerun. Until then, no acceptance claim may rely on stable absence or on the post-lock `Expired` guard as proven.
- **B46 (implementation pending):** the release reason is approved but not implemented; the event, persistence, mapper, documentation and payload tests must change together. Historical events without `reason` remain unknown.
- **Alert platform (pending):** the semantics of `stale`/`warning`/`critical` are approved, but the sample store and deduplication/escalation platform are not chosen. A new database table would require explicit approval and is not part of Block 01.
- **Failover (B50-A):** accepted residual operational risk. There is no application-level fencing, primary generation, epoch or clock ID, and Orders cannot automatically invalidate evidence from a previous primary. The operational assumptions, response and drills are mandatory; they are not a technical guarantee.
- Stripe recovery beyond idempotency retention relies on stored identifiers and listing by PaymentIntent/created window; unresolvable cases go to operational review by design.
- Confirming “reservation still valid” near the 15-minute boundary needs the exact check/grace rule fixed in the plan.
- Runner topology in Supervisor/Docker (scheduler loop, publisher loop, consumers) must be designed so processes actually run locally and in tests' Docker environment.
- OD-002 remains open; consumers must not depend on aggregate versions.

## 14. Out of scope and follow-up

Fulfillment, accounts, Catalog, promotions, taxes, other providers/payment methods, price administration, order listing and physical deletion remain future work. Extracting Checkout into its own bounded context is a future option if its complexity grows.
