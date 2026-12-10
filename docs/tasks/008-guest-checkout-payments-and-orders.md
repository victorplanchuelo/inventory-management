# Task 008 — Guest Checkout, Payments and Order Confirmation

**Status:** Proposed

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
- Integration events: existing Inventory reservation/release facts; new Payments payment/refund facts; Orders order confirmed/cancelled facts once its producer is wired. No aggregate versions.
- Persistence: Orders (attempts and attempt lines/snapshots, buyer snapshot, access token hash, notification intents, prices, line snapshots/totals), Inventory (reservation requests, reservation expiry), Payments (payments, refunds, provider events). Each context keeps its own Outbox/Inbox where it publishes/consumes.

## 8. Evolutions of Task007 contracts (justified)

### 8.1 Cancelling a confirmed order

Task007 rejects cancelling `Confirmed` orders (409 `order_cancellation_requires_reservation_release`). Task008 supersedes this: cancellation of `Pending` and `Confirmed` orders coordinates reservation release and, when captured, a full refund. Races with capture are resolved by never confirming a cancelled order and refunding instead.

### 8.2 Line modification — proposed implementation contract (pending approval)

The agreed policy is in ADR 006 §7. The implementation contract below is **proposed and not yet approved**; it is recorded verbatim in `docs/architecture/guest-checkout-and-payments.md` §7 for documentation review, including guarantees G1–G6:

- one atomic full-replacement operation (`ReplaceOrderLines`, proposed `PUT /orders/{orderId}/lines`) instead of separate add/remove/update operations;
- serialization of replacement and checkout-start through the **same `orders` row lock**, with eligibility, line revision and snapshots re-read under the lock (G1), plus the verification evidence required in the architecture document §7.4;
- an immutable attempt snapshot (lines, prices, currency, total, line revision) taken at checkout-start;
- server-side price recomputation on every replacement; client prices never authoritative;
- replay safety and the proposed error catalogue;
- required changes to `Order`, `OrderLine`, `MySqlOrderRepository` (explicit line-persistence path replacing today's status-only `save()` for this operation), mappers, `OrderResponse`, creation validation and Task007 tests.

Until this detail is explicitly approved, implementers must not choose it silently, and existing immutability tests remain the contract.

## 9. Testing strategy

- Domain unit tests: attempt/payment/refund/line-replacement state machines and invariants, including illegal transitions.
- Application unit tests with fake ports: reservation replay/conflict, unknown payment handling, confirmation preconditions, cancellation compensation, expiry precedence, notification intent creation.
- Integration tests on real MySQL: atomic batch reservation with all-lines reporting; reservation-request replay and conflict; idempotent release; reservation expiry vs capture races; single-active-attempt enforcement; line replacement vs checkout-start serialization proven in both orderings with independent connections and observed MySQL lock waits (extending the Task007 concurrency pattern), including the non-authoritative pre-check case and the absence of partial state; capture-vs-cancel and capture-vs-expiry races; webhook duplicate delivery; reconciliation recovery after restart; notification intent recovery under at-least-once semantics (duplicates possible only in the SMTP-to-`Sent` window).
- API tests: checkout start, secure access (valid, expired, revoked, identifier-only), line replacement acceptance/rejection window, confirmed cancellation, webhook signature failures, problem responses.
- Existing suites must keep passing except the Task007 expectations explicitly superseded in §8, which are updated with justification.

## 10. Dependencies

- `stripe/stripe-php`, confined to Payments Infrastructure, is proposed and requires explicit approval (justification: typed API access and webhook signature verification; hand-rolled HMAC/HTTP would duplicate security-critical code). Test-mode keys only; live keys rejected.
- No other new dependency is proposed. Laravel Mail, Mailpit, RabbitMQ (`ext-amqp`), the existing Outbox/Inbox and MySQL are reused after inspection.

## 11. Acceptance criteria

- An order is created `Pending` with a buyer snapshot and price-snapshotted lines and a backend-computed total; client-sent prices/totals are never authoritative.
- Only one checkout attempt per order is active; a new attempt starts only after the previous ended `Failed`/`Expired` while the order remains active, and renews the order inactivity deadline.
- Reservation is atomic: insufficient stock for any line creates no reservation and starts no payment, and reports every unavailable product.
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
- Full test suite, ECS and PHPStan pass without new baseline entries.

## 12. Documentation updates applied with this specification

- ADR 006 (new) and ADR 002 status note (superseded in part).
- `docs/architecture/guest-checkout-and-payments.md` (new).
- `docs/architecture/architecture.md`, `docs/architecture/domain-model.md`, `docs/architecture/orders-domain-and-lifecycle.md` (Task008 evolution note), `docs/project/product-overview.md`, `docs/project/requirements.md`, `docs/project/acceptance-criteria.md`.
- `docs/architecture/open-decisions.md` (OD-001/OD-006 decided by ADR 006; OD-002/OD-005 notes).
- `docs/README.md`, `docs/tasks/README.md` indexes.

## 13. Risks and open decisions during planning

- The line-replacement contract detail (§8.2) is proposed, not approved.
- Stripe recovery beyond idempotency retention relies on stored identifiers and listing by PaymentIntent/created window; unresolvable cases go to operational review by design.
- Confirming “reservation still valid” near the 15-minute boundary needs the exact check/grace rule fixed in the plan.
- Runner topology in Supervisor/Docker (scheduler loop, publisher loop, consumers) must be designed so processes actually run locally and in tests' Docker environment.
- OD-002 remains open; consumers must not depend on aggregate versions.

## 14. Out of scope and follow-up

Fulfillment, accounts, Catalog, promotions, taxes, other providers/payment methods, price administration, order listing and physical deletion remain future work. Extracting Checkout into its own bounded context is a future option if its complexity grows.
