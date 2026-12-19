---
name: "2026_12_19-task008-block01-checkout-coordination"
description: "Implement Task008 Block 01 checkout-to-reservation coordination in ordered phases F0-F6, preserving the approved contracts, invariants, exclusions and real-MySQL verification gates."
created_at: "2026-12-19T12:10:09Z"
status: "Proposed"

created_by:
  tool: "OpenCode"
  model:
    name: "DeepSeek V4.1 Flash 1214 Free"
    version: "1214"
    reasoning_effort: "high"

has_completed_all_phases: false
---

# Task008 Block 01: Checkout-to-Reservation Coordination

## Goal

Implement Task008 Block 01 as the approved ordered delivery F0 through F6: freeze independent pure contracts, add commercial snapshot capture and copy, implement the Inventory reservation-request protocol with release and expiry, persist durable checkout attempts with canonical idempotent start, implement the Orders coordination state machine, cancellation and presenter, add recovery with exact UNKNOWN and NOT_FOUND STABLE classification, and close with real MySQL T1-T4b application integration and quality gates. Block 01 does not expose public checkout routes or payments and does not implement any Block 02 capability.

## Context

### Authoritative references

- [AGENTS.md](../../../AGENTS.md): mandatory workflow, architecture, testing, static-analysis and security rules.
- [docs/README.md](../../../docs/README.md): documentation index and workflow.
- [docs/tasks/008-bloque-01-coordination-design-review.md](../../../docs/tasks/008-bloque-01-coordination-design-review.md): authoritative v15 Block 01 design, states, races, classification rules and test expectations.
- [docs/architecture/guest-checkout-and-payments.md](../../../docs/architecture/guest-checkout-and-payments.md): ownership, attempt lifecycle, snapshots, canonical HTTP response and recovery architecture.
- [docs/tasks/008-guest-checkout-payments-and-orders.md](../../../docs/tasks/008-guest-checkout-payments-and-orders.md): Task008 scope, acceptance criteria and open items.
- [docs/adr/006-guest-checkout-and-cross-context-coordination.md](../../../docs/adr/006-guest-checkout-and-cross-context-coordination.md): approved coordination and commercial-snapshot decisions.
- [docs/architecture/architectural-reference.md](../../../docs/architecture/architectural-reference.md): layer responsibilities, primitive mapping and testing conventions.

### Existing code and test surfaces to inspect

- [src/Inventory/Application/ReserveStockBatch/ReserveStockBatchCommandHandler.php](../../../src/Inventory/Application/ReserveStockBatch/ReserveStockBatchCommandHandler.php): current non-idempotent batch reservation path.
- [src/Inventory/Domain/StockItem.php](../../../src/Inventory/Domain/StockItem.php): current stock and reservation aggregate behavior.
- [src/Inventory/Domain/StockReservation.php](../../../src/Inventory/Domain/StockReservation.php): current reservation state and release behavior.
- [src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php](../../../src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php): current stock locking and persistence path.
- [src/Orders/Domain/Order.php](../../../src/Orders/Domain/Order.php), [OrderLine.php](../../../src/Orders/Domain/OrderLine.php) and [OrderLines.php](../../../src/Orders/Domain/OrderLines.php): current Order aggregate and line rules.
- [src/Orders/Application/Order/Create/OrderCreator.php](../../../src/Orders/Application/Order/Create/OrderCreator.php): current order creation.
- [src/Orders/Application/Order/Cancel/OrderCanceller.php](../../../src/Orders/Application/Order/Cancel/OrderCanceller.php): current cancellation path.
- [src/Orders/Infrastructure/Persistence/Repositories/MySqlOrderRepository.php](../../../src/Orders/Infrastructure/Persistence/Repositories/MySqlOrderRepository.php): current status-only `save()` and add path.
- [src/Orders/Infrastructure/Persistence/Mappers/OrderPersistenceMapper.php](../../../src/Orders/Infrastructure/Persistence/Mappers/OrderPersistenceMapper.php): current Orders persistence mapping.
- [tests/Shared/Infrastructure/PhpUnit/MySqlCoordinationTestCase.php](../../../tests/Shared/Infrastructure/PhpUnit/MySqlCoordinationTestCase.php): real MySQL/InnoDB coordination harness.
- [tests/Integration/Orders/Application/OrderCancellationConcurrencyTest.php](../../../tests/Integration/Orders/Application/OrderCancellationConcurrencyTest.php): existing real-lock concurrency test pattern.
- [tests/Integration/Inventory/Application/Coordination](../../../tests/Integration/Inventory/Application/Coordination): existing probe-derived T1-T4 coordination test area.
- [database/migrations](../../../database/migrations): schema, constraint and migration conventions.
- [phpunit.xml](../../../phpunit.xml), [ecs.php](../../../ecs.php) and [phpstan.neon](../../../phpstan.neon): test suites, style and static analysis.

### Fixed cross-cutting constraints

- Respect the approved order F0 -> F1 -> F2 -> F3 -> F4 -> F5 -> F6 and complete each phase gate before starting the next.
- Inventory owns request identity, immutable persisted `F_R`, original close reason, reservation lines and atomic close/expiry. Orders owns attempt state, deadline, commercial snapshot, idempotency and business terminal classification.
- Cross-context Inventory calls happen only outside Orders database transactions and without Orders row locks.
- Domain logic does not depend on Laravel or Infrastructure. Application orchestrates use cases. Infrastructure implements external dependencies.
- No microservices, no Redis, no Event Sourcing, no new framework major versions, no frontend and no unrelated refactors.
- Real integration and concurrency tests use MySQL/InnoDB, independent connections, real locks and waits, and observed `performance_schema` waits. Do not use SQLite or mocked locks; mocks may only simulate transport failures.
- Every phase must keep existing behavior and tests passing unless an explicitly approved change requires an update. ECS and PHPStan/Larastan must pass without adding or modifying `phpstan-baseline.neon`.
- Approved operational values: reservation TTL 15 minutes, lease 30 seconds, Inventory call timeout 10 seconds, backoff `1/5/15/60/300 s`, configured sweep/recovery batch sizes. Idempotency retention is exactly 24 hours and is not a freely configurable contract in Block 01.
- The approved HTTP idempotency fingerprint helper uses `METHOD\nNORMALIZED_ROUTE\nCANONICAL_BODY`, empty body and `{}` normalized to `{}`, object keys sorted by UTF-8 bytes, array order preserved, UTF-8 without insignificant whitespace, `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, lowercase SHA-256, and golden vector `63f9873366f1ef260327f3e74ec533acffd475adf76a0fdb0823bc2ee5eb6d78`. It is independent from Inventory `F_R`.
- Approved decisions remain closed: B47-B/B47-B-1, B46, B42/T4b, E-B pre-deadline gate, immutable `F_R`, independent `deadlineMismatch`, persisted-state compatibility, special `ALREADY_RELEASED` classification/audit, late initial reservation flow, literal replay/canonical first response/worker recovery, read-only `GET`, B51 runtime exclusion and B7/public-route exclusion.
- Explicit exclusions from Block 01: public checkout routes `POST/GET /orders/{orderId}/checkout`, guest tokens/auth guards/public recovery routes, checkout feature flags, Stripe/payments, Block 02, line replacement (§8.2), B51 runtime evaluator/query/table/external alerting, and buyer snapshot/guest fields. B7 remains open.
- Existing legacy individual reservations without request identity remain `request_id = NULL`, unswept and unchanged. No legacy commercial snapshot backfill is allowed.
- Do not implement before explicit approval of this plan and of each phase.

## Phases

### F0: Freeze contracts, pure algorithms and test seams

#### Description

Establish the non-negotiable pure contracts, deterministic fingerprints, identifier derivation and enum values before any persistence or behavior change. Both contexts reproduce literal independent golden vectors so a shared serialization mistake cannot pass unnoticed.

#### Public contracts

**Created - Inventory domain**

- `Manager\Inventory\Domain\ReservationRequest\ReservationFingerprint`: canonical reservation fingerprint `F_R`.
- `Manager\Inventory\Domain\ReservationRequest\ReservationIdGenerator`: deterministic line reservation identifier.
- `Manager\Inventory\Domain\ReservationRequest\ReservationOutcome`: approved outcomes including `RESERVED`, `REJECTED`, `DEADLINE_PASSED`.
- `Manager\Inventory\Domain\ReservationRequest\ReservationLineStatus`: persisted line states including `ACTIVE`, `RELEASED`, `EXPIRED`, `CONFIRMED_HOLD`.
- `Manager\Inventory\Domain\ReservationRequest\ReleaseReason`: `expired`, `deadline`, `cancelled`, `incident`, `explicit`, `integrity`.

**Created - Orders domain/application**

- `Manager\Orders\Domain\Checkout\ReservationFingerprint`: independent implementation of Inventory `F_R`, not the HTTP idempotency fingerprint.
- `Manager\Orders\Domain\Checkout\ReservationIdGenerator`: independently reproduces the Inventory deterministic IDs.
- `Manager\Orders\Domain\Checkout\AttemptStatus`, `ReservationState`, `ClosingReason`, `ReservationBlocker` and attempt/request/reservation-line identifier value objects.
- `Manager\Orders\Application\Checkout\Idempotency\HttpIdempotencyFingerprint`: approved HTTP request fingerprint helper.
- Operational configuration contract for the approved TTL, lease, timeout, backoff and batch values; retention is fixed at 24 hours and not exposed as freely configurable.

**Tests and test seams**

- Extend `tests/Shared/Infrastructure/PhpUnit/MySqlCoordinationTestCase.php` only where needed for real-MySQL cleanup and coordination helpers.

#### Tasks

- [ ] Implement the canonical reservation fingerprint in Inventory with canonical JSON key order `v, orderId, expiresAt, lines`, line keys `productId, quantity, reservationId`, lines sorted by lowercase `productId`, and immutable `F_R` semantics.
- [ ] Implement the same pure algorithm independently in Orders without introducing a shared kernel solely for this algorithm.
- [ ] Implement the deterministic reservation identifier in both contexts with namespace literal `c85c4310-f81d-5050-9401-2e06125df7f9` and name `v1|lower(R)|lower(productId)`.
- [ ] Implement the approved contract enums and value objects with stable string values and validation, including recognized-but-rejected `CONFIRMED_HOLD`.
- [ ] Implement the Orders HTTP idempotency fingerprint helper with the exact approved normalization and serialization contract, including empty body and `{}` equivalence, key sorting, preserved array order, slash/Unicode settings, lowercase SHA-256 and golden vector `63f9873366f1ef260327f3e74ec533acffd475adf76a0fdb0823bc2ee5eb6d78`.
- [ ] Encode the approved operational numeric values without introducing feature flags. Keep idempotency retention fixed at exactly 24 hours.
- [ ] Add separate `FingerprintGoldenVectorTest` suites in Orders and Inventory asserting the exact canonical input, 343 bytes and SHA-256 `225325c8dffcb03e465d8f5786ae5a4aafa3eee5e3a3554f541e06ae8e5653f0`.
- [ ] Add perturbations for quantity, input order, UUID case, timezone/microseconds and product to each golden-vector suite.
- [ ] Add `ReservationIdGoldenVectorTest` suites asserting golden IDs `d540169e-39e2-5bb0-898e-3e4b2f66b820` and `ed3e88a1-ba5e-507a-865b-9693d4f90640`.
- [ ] Add HTTP idempotency fingerprint tests for exact serialization, empty/`{}` equivalence, object sorting, array order, slashes, Unicode, golden vector and separation from `F_R`.
- [ ] Add boundary tests proving expiry predicates use `>=` and lease validity uses `<`.
- [ ] Extend the real-MySQL coordination base only with reusable cleanup/helper seams needed by later phases; do not add production behavior.

#### Verification and acceptance gate

- [ ] Both contexts independently match the literal `F_R` and reservation-ID vectors.
- [ ] The HTTP idempotency fingerprint matches its literal golden vector and is verifiably separate from `F_R`.
- [ ] No existing behavior changes and no persistence is introduced in F0.
- [ ] `php vendor/bin/phpunit tests/Unit/Inventory tests/Unit/Orders` passes.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F0 contracts, golden-vector evidence, test results and diff for review. Suggest a commit message. Do not start F1 until explicitly approved.

### F1: Additive commercial-snapshot persistence, order capture and price provisioning

#### Description

Orders becomes the sole capture point for the commercial snapshot on order creation. The schema changes are additive and nullable for legacy orders, prices are explicit and server-side, and checkout never reprices. This phase implements B47-B/B47-B-1 capture without enabling public checkout.

#### Migrations

- `database/migrations/2026_12_19_000001_create_product_prices_table.php`: `product_prices` with product reference, `amount_cents`, `currency`, timestamps and supporting constraints/indexes; no admin endpoint.
- `database/migrations/2026_12_19_000002_add_commercial_snapshot_to_orders_and_order_lines.php`: nullable additive `orders.currency`, `orders.total_cents`, `orders.line_revision`; nullable additive `orders_order_lines.unit_price_cents`, `orders_order_lines.currency`, `orders_order_lines.line_total_cents`; supported non-negative/arithmetic constraints while domain validation remains definitive.

#### Public contracts

**Created/modified - Orders domain**

- Commercial value contracts for currency, unit price, line total, order total and line revision, plus immutable snapshot accessors.
- Extend `Order`, `OrderLine` and `OrderLines` to carry immutable commercial values, enforce `lineTotal = quantity * unitPrice`, enforce `orderTotal = sum(lineTotal)`, and require one currency across all lines and order total.
- Legacy reconstitution preserves absence of snapshot as a non-checkoutable state; absence is never defaulted or backfilled.

**Created/modified - Orders application/infrastructure**

- Product-price application port and MySQL reader under Orders application/infrastructure, reading explicit `product_prices` rows only.
- `OrderCreator` reads prices server-side and creates the complete commercial snapshot and initial `lineRevision` in the creation transaction.
- Missing price is an explicit rejection/422-class application outcome, never a zero/fallback price.
- Update Orders models, mapper and `MySqlOrderRepository::add()` to persist the snapshot atomically. Keep `MySqlOrderRepository::save()` status-only.
- Reviewed, versioned and idempotent deployment data artifact for initial `EUR` prices from the approved business price list. Do not invent prices in code or include test fixtures in production data.

#### Tasks

- [ ] Create the two additive migrations with MySQL-compatible constraints, indexes and down migrations.
- [ ] Implement Orders commercial-snapshot domain values and arithmetic/currency validation.
- [ ] Implement the product-price port and MySQL reader without adding an admin endpoint or new bounded context.
- [ ] Update order creation to load every required price explicitly before constructing and persisting the order.
- [ ] Reject missing prices explicitly before persistence, using the existing order-creation problem-response conventions for a 422-class outcome.
- [ ] Update persistence mapping and `add()` to write order and line snapshot fields atomically. Do not change `save()` beyond status persistence.
- [ ] Preserve legacy rows with `NULL` snapshot fields and add no backfill migration or fallback read.
- [ ] Create the reviewed idempotent deployment price-provisioning artifact for production/staging, separated from test fixtures. Document the prerequisite that every product allowed for new orders has an explicit row before activation.
- [ ] Ensure later price changes affect only future orders and never mutate existing snapshots.
- [ ] Add unit tests for snapshot capture, missing price rejection, currency consistency, line/order arithmetic, legacy absence and absence of fallback.
- [ ] Add integration tests for snapshot persistence, atomic order/line insert, price change immutability, nullable/unbackfilled legacy rows and idempotent seed execution that does not alter existing orders.
- [ ] Add/update the documented test coverage represented by `OrderCapturesCommercialSnapshotTest` and the non-public-snapshot prerequisite behavior; do not mount public checkout routes.

#### Verification and acceptance gate

- [ ] Every newly created order has a complete commercial snapshot sourced only from explicit `product_prices` rows.
- [ ] Current prices are read only during order creation in Block 01.
- [ ] Missing prices fail closed with no fallback, zero price or partial order.
- [ ] Legacy orders remain nullable, unbackfilled and non-checkoutable.
- [ ] Existing Orders tests and APIs remain green.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F1 migrations, snapshot behavior, deployment artifact, test results and diff for review. Suggest a commit message. Do not start F2 until explicitly approved.

### F2: Inventory reservation-request protocol, idempotency, release and expiry

#### Description

Deliver the authoritative Inventory request model: atomic reserve-or-report-all-failures with immutable request outcome and fingerprint, exact replay/conflict behavior, read-only authoritative Get, atomic batch release with `deadlineMismatch` and persisted-state compatibility, expiry sweep, and B46 release-reason events.

#### Migrations

- `database/migrations/2026_12_19_000003_create_inventory_reservation_requests_table.php`: request id, order id, persistent immutable fingerprint, `expires_at`, expected line count, nullable outcome, nullable immutable `release_reason`, timestamps and indexes.
- `database/migrations/2026_12_19_000004_create_inventory_reservation_request_lines_table.php`: complete expected lines, deterministic reservation IDs and persisted failure details needed for exact replay.
- `database/migrations/2026_12_19_000005_add_reservation_request_to_inventory_stock_reservations.php`: nullable request link for legacy rows, extend status domain with `expired` and reserved `confirmed_hold`, indexes; no backfill.

#### Public contracts

**Created/modified - Inventory domain**

- `ReservationRequest` aggregate, request lines and repository port.
- Evolve `StockItem` and `StockReservation` for request linkage, requested/effective/original release reasons, atomic request close, expiry and reserved `confirmed_hold` status.

**Created/modified - Inventory application**

- Rework `ReserveStockBatch` command/handler to accept caller-supplied request identity, original deadline and deterministic line reservation IDs; validate IDs; insert request first; lock stock in ascending product order; check the Inventory DB clock in a post-lock statement; reserve all lines or persist and report all failures; store immutable outcome/fingerprint; replay original outcome plus current persisted line state and original reason; reject same identity with a different fingerprint as a conflict.
- `GetReservationRequest`: read-only authoritative query with explicit `READ COMMITTED`, blocking `FOR SHARE`, `t0` captured before the read, and timeout/error mapped to `UNKNOWN`; returns request id, authoritative `expiresAt`, state, outcome and persisted original reason; never returns `deadlineMismatch`.
- `ReleaseReservationBatch`: atomic batch close returning mandatory variants `RELEASED`, `ALREADY_RELEASED`, `HOLD_ACTIVE`, `NO_HOLD`, `NOT_FOUND`, `UNKNOWN`; validate immutable stored deadline/fingerprint, independent `deadlineMismatch`, persisted-state/original-reason compatibility, all integrity combinations and no partial response; never publish a second event on replay or `ALREADY_RELEASED`.
- `ExpireReservationBatch`: one locked request per transaction using `FOR UPDATE SKIP LOCKED`, one close path without reacquiring the request lock, idempotent second sweep.

**Created/modified - Inventory infrastructure and events**

- Request repositories, models, mappers and transaction adapter.
- Update `MySqlStockItemRepository` lock order so the request row is locked before stock rows.
- Legacy individual reservations remain `request_id = NULL` and unswept.
- B46: update `ReservationReleasedDomainEvent`, primitives, mapper and recorder. New events require `reason = effectiveReleaseReason` from persisted `release_reason`; historical missing reason means unknown; replay/`ALREADY_RELEASED` never republishes or rewrites; no expiry-specific event is added.

#### Tasks

- [ ] Create the three migrations with status/constraint/index rules aligned to the v15 design and MySQL 8 behavior.
- [ ] Implement the `ReservationRequest` aggregate and repository port with immutable identity, fingerprint, deadline, lines, outcome and release reason.
- [ ] Rework batch reservation to insert/check the request before stock work, lock stock ascending, and evaluate deadline only after locks with Inventory DB time.
- [ ] Implement deterministic caller-provided reservation IDs and validate their coherence with the request fingerprint.
- [ ] Implement all-lines failure reporting and batch atomicity: no partial reservation or stock mutation is persisted.
- [ ] Implement exact replay returning original outcome plus authoritative current line state and original reason; reject fingerprint reuse as conflict.
- [ ] Implement `GetReservationRequest` as read-only with explicit `READ COMMITTED`, `FOR SHARE`, `t0` before read and timeout/error-to-`UNKNOWN` mapping.
- [ ] Implement `ReleaseReservationBatch` variants and mandatory fields, including `reservationRequestId`, `fingerprint`, `outcome`, `expectedLineCount`, `storedExpiresAt`, `deadlineMismatch`, requested/effective/original reasons, complete reservations/failures as applicable.
- [ ] Implement independent `deadlineMismatch` validation and persisted-state compatibility: `expired` requires `EXPIRED`; `deadline/cancelled/incident/explicit/integrity` require `RELEASED`; `ALREADY_RELEASED` follows the real original close, not the last requested operation.
- [ ] Implement valid and invalid integrity combinations, including `RELEASED + deadlineMismatch=true`, `ALREADY_RELEASED + deadlineMismatch=true`, `NO_HOLD + deadlineMismatch=true`, and invalid `HOLD_ACTIVE` combinations, without terminalizing from invalid evidence.
- [ ] Implement `ExpireReservationBatch` with `FOR UPDATE SKIP LOCKED`, single close path and idempotent repeat.
- [ ] Update the stock repository lock order and persistence mapping for request link, reasons and new statuses.
- [ ] Update the B46 domain event, primitives, mapper, recorder and payload tests; preserve historical unknown absence and no event on replay.
- [ ] Add unit tests for IDs/fingerprint validation, close predicate by reason, persisted-state compatibility, `RELEASED` versus `ALREADY_RELEASED`, deadline-mismatch combinations, no-hold/unknown mapping and event payloads with/without reason.
- [ ] Add integration tests for reserve/replay/conflict, complete failure reporting, batch atomicity, counters, Get stability/timeout, release/expiry concurrency, single lock acquisition and outbox atomicity.
- [ ] Translate T1-T4a into real application integration tests:
  - [ ] `AbsenceProofUncommittedInsertTest`: actual Get handler waits on an uncommitted insert; FOUND after commit and absence only after rollback.
  - [ ] `AbsenceProofNoLateReservationTest`: after stable absence no valid late hold commits.
  - [ ] `AbsenceProofLockTimeoutTest`: real 1205/1213 maps through the adapter to `UNKNOWN` with no mutation.
  - [ ] `DeadlineCheckLockWaitCrossesDeadlineTest`: actual Reserve waits on the stock lock and post-lock Inventory DB clock yields `DEADLINE_PASSED` without reservation.
- [ ] Treat failure of T1 under `READ COMMITTED` as a hard stop for T1-T4a: record evidence and require an explicit strategy decision; never silently switch isolation or locking.

#### Verification and acceptance gate

- [ ] Request identity, fingerprint, replay/conflict, Get, Release, expiry and B46 event contracts pass through real application handlers and adapters.
- [ ] Existing Inventory reservation and release behavior remains compatible; legacy reservations stay unswept.
- [ ] T1-T4a pass as real-MySQL application integration tests.
- [ ] `php vendor/bin/phpunit tests/Unit/Inventory tests/Integration/Inventory tests/Integration/Shared/Infrastructure/Outbox` passes.
- [ ] `php vendor/bin/phpunit` passes for existing affected suites.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F2 protocol, migrations, real-MySQL evidence, test results and diff for review. Suggest a commit message. Do not start F3 until explicitly approved.

### F3: Checkout attempt persistence, snapshot copy and idempotent start

#### Description

Persist the durable checkout attempt and immutable snapshot copy before any Inventory call. Implement the initial creator lease and canonical idempotency row, including the exact recovery branch for an existing key whose response pair is still `NULL`. No public route is mounted.

#### Migrations

- `database/migrations/2026_12_19_000006_create_checkout_attempts_table.php`: identities, status/reservation state, deadline, immutable expected fingerprint, closing/blocker/release/resolution fields, leases, attempt count, next-attempt/backoff, totals/revision, generated unique `active_order_id` for non-terminal states, timestamps. `updated_at` must not auto-change on claim, lease or backoff.
- `database/migrations/2026_12_19_000007_create_checkout_attempt_lines_table.php`: immutable snapshot copy with deterministic line reservation IDs.
- `database/migrations/2026_12_19_000008_create_checkout_attempt_incidents_table.php`: append-only integrity/deadline audit with the approved evidence fields.
- `database/migrations/2026_12_19_000009_create_orders_checkout_idempotency_table.php`: order+endpoint+key unique, request fingerprint, nullable attempt ID, nullable `response_status`, nullable exact-byte `response_body`, timestamps/expires_at, and a database constraint enforcing status/body are both NULL or both non-NULL.

#### Public contracts

**Created - Orders domain/application**

- `CheckoutAttempt`, `CheckoutAttemptLine`, repository and transaction ports under Orders.
- Start use case under `src/Orders/Application/Checkout/Start/` and response/presenter contracts only, with no public route.
- `InventoryReservationPort` and adapter; checkout-start has no `ProductPriceReader` dependency.
- Explicit `OrderRepository` lock-with-lines operation; no uninstrumented eager load.
- Checkout idempotency repository/transaction contract enforcing paired status/body updates.

**Idempotency and canonical first-response contract**

- Before first canonical response persistence, `response_status` and `response_body` are both `NULL`.
- They are written atomically as one pair in one conditional update and never individually.
- A same-key/same-fingerprint retry finding an existing key with both fields `NULL`:
  - does not create another `CheckoutAttempt`;
  - does not call Inventory;
  - does not claim, replace or modify the creator lease;
  - reads the authoritative current attempt state;
  - builds the first actual response (`202` for non-terminal `Pending`/`Releasing`; `200` for `Active` or terminal);
  - atomically persists status and exact-byte body as a pair conditional on both remaining `NULL`;
  - if the conditional update affects 1 row, returns that response without `Idempotent-Replayed`;
  - if it affects 0 rows, rereads and returns the exact persisted response with `Idempotent-Replayed: true`;
  - if both fields remain `NULL` after reread, reports an invariant/persistence error rather than returning a provisional response.
- Existing persisted responses replay literally without eligibility, Inventory or attempts. Different fingerprint returns `422 idempotency_key_reuse`, including over historical `409`.
- Retention is exactly 24 hours from creation and is not freely configurable. Within retention all existing rows replay literally. Expired-but-not-yet-purged rows still replay literally. Periodic purge deletes only rows past exactly 24 hours; after purge the key is absent and follows new-key ordering/eligibility subject to active-attempt constraints. Purge never rerenders or mutates a live row.
- The worker never writes or modifies the idempotency row. GET-equivalent reads are read-only.

#### Tasks

- [ ] Create the four migrations with generated active-order uniqueness, paired null/non-null check, indexes and down migrations.
- [ ] Implement attempt/line aggregates or domain values with immutable snapshots, state fields, lease/token fields, attempt count, scheduling fields and invariants.
- [ ] Implement attempts, lines and incidents persistence without auto-updating `updated_at` on claim/lease/backoff.
- [ ] Implement snapshot copy from the order and validate completeness, equality to order snapshot and arithmetic/currency before the initial commit; reject invalid or legacy snapshots before any Inventory call.
- [ ] Implement the start transaction: validate order/key before transaction; lock `orders` then `orders_order_lines` with blocking reads; perform key/fingerprint decision before eligibility; apply the both-NULL canonical response branch; otherwise evaluate eligibility; create attempt, copy snapshot, insert initial lease token in the same INSERT and create idempotency row; commit before any Inventory call.
- [ ] Ensure checkout-start does not depend on or invoke `ProductPriceReader` and that a later price change cannot alter snapshot copies.
- [ ] Implement the idempotency record with paired nullable response fields and the atomic conditional pair update.
- [ ] Implement literal replay and the exact existing-key/NULL-response recovery branch, including no new attempt, no Inventory call, no lease claim or replacement, authoritative read, first-response construction, winner without replay, loser reread with replay, and invariant error if both remain NULL.
- [ ] Implement `diff fingerprint -> 422 idempotency_key_reuse` precedence, including when a historical `409` exists.
- [ ] Implement fixed 24-hour retention and purge-only deletion. Do not add a freely configurable retention setting or mutate rows on read.
- [ ] Implement the Inventory reservation port and adapter used by checkout start; call Inventory outside the transaction with the creator token.
- [ ] Implement the explicit order lock-with-lines repository operation and keep it free of hidden eager-loading behavior.
- [ ] Add unit/application tests for aggregate invariants, snapshot copy/equality/arithmetic, initial lease in INSERT, no intermediate claim, idempotency ordering and paired null/non-null constraints.
- [ ] Add integration tests for snapshot copy without price read, invalid snapshot aborting before Inventory, price-change immutability and legacy snapshot rejection.
- [ ] Add HTTP/application-contract idempotency tests for literal replay, historical `409` same/different fingerprint, canonical first response from both-NULL including no attempt/no Inventory/no lease change, winner and loser behavior, invariant error after persistent NULL, worker never writing the row, fixed 24-hour boundary, expired-unpurged literal replay, post-purge new-key behavior and `409` with nullable attempt ID.
- [ ] Add real-MySQL concurrency tests for two starts with same/different keys, unique active-attempt control, and competing first-response persistence with only one winner and the loser rereading the persisted literal response with replay.
- [ ] Do not register checkout routes, tokens or feature flags.

#### Verification and acceptance gate

- [ ] Snapshot copy and initial lease are committed before any Inventory call.
- [ ] Only one non-terminal attempt can exist per order.
- [ ] Literal replay is preserved for 24 hours and until purge; canonical first-response recovery matches the approved winner/loser/invariant contract.
- [ ] Worker never writes idempotency and GET-equivalent reads never mutate state.
- [ ] No public route, guest token or checkout flag exists.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders` passes.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F3 migrations, start/idempotency behavior, concurrency evidence, test results and diff for review. Suggest a commit message. Do not start F4 until explicitly approved.

### F4: Orders coordination state machine, terminal protocol, cancellation and presenter

#### Description

Implement evidence classification and coordination use cases, including the late-initial reservation flow, the uniform terminal write protocol, cancellation interaction with non-terminal attempts and the public presenter contract. No public checkout route is mounted.

#### Public contracts

**Created/modified - Orders application**

- `ReservationEvidenceClassifier` implementing E-A/E-B/E-R/E-C, all 11 E-B checks, immutable expected fingerprint, `storedExpiresAt === E`, independent `deadlineMismatch`, persisted-state/original-reason compatibility, special `ALREADY_RELEASED` classification/audit, §5.3 terminal precedence and rule-0 gate.
- Coordination use cases under `src/Orders/Application/Checkout/Coordination/`:
  - late initial active evidence never writes `Active` when post-lock `decision_time >= E`; mandatory `GetReservationRequest(R,E)` with same `R`; release/terminalize under approved rules; preserve existing `closingReason` as specified for recovery in F5;
  - all terminal writes through `CheckoutAttemptTransaction`: lock attempt row, read independent post-lock `SELECT UTC_TIMESTAMP(6)`, conditional tuple/lease update, `reservation_deadline <= decision_time` only for `Expired`; 0 rows rereads and never retries with the same token.
- Extend `OrderCanceller` and persistence for a `Pending` order with a non-terminal attempt: under the order lock set or retain closing reason, set release intent and invalidate lease, then commit cancellation. No Inventory call occurs under the lock. Existing confirmed-order cancellation behavior remains Block 01 behavior.
- Presenter under Orders application/response: two-axis `status` and `reservationState`, public blocker `null|incident`, terminal reason `stock_rejected|expired|cancelled|incident`; no internal fields.

#### Tasks

- [ ] Implement `ReservationEvidenceClassifier` with closed evidence categories and no ambiguous fallback.
- [ ] Implement all 11 mandatory E-B validation points: identity, fingerprint, deadline, outcome/failures, completeness, line content/IDs, terminal state, original reason, persisted compatibility, operation/result coherence and no partial response.
- [ ] Enforce immutable expected fingerprint computed once from original parameters; compare returned fingerprint and `storedExpiresAt == E`; never recalculate `F_R` with another deadline.
- [ ] Implement independent `deadlineMismatch` validation and all integrity combinations, special `RELEASED` versus `ALREADY_RELEASED` semantics, and the explicit `ALREADY_RELEASED + deadlineMismatch=true + originalReleaseReason=expired + EXPIRED` audit/classification.
- [ ] Implement late-initial flow: if complete active evidence is received with post-lock `decision_time < E`, it may become `Active`; with `>= E`, never `Active`, call mandatory `Get(R,E)`, transition to `Releasing + ReleasePending` when still active, apply full E-B/§5.3 when terminal or remain non-terminal `UNKNOWN` for worker recovery when inconclusive.
- [ ] Implement shared `CheckoutAttemptTransaction` terminal protocol for `Expired`, `Failed` and `Cancelled` with row lock, independent post-lock `decision_time`, tuple/lease guards and conditional update; zero rows means authoritative reread, never same-token retry.
- [ ] Keep the `Expired` deadline predicate in the same conditional update and never decide it from a pre-lock value or Inventory clock alone.
- [ ] Implement the §5.3 precedence rules: cancellation first, incident/rejection/deadline-mismatch integrity next, then effective close reason/E-A evidence; rule-0 gate prevents any terminal when valid E-B is by `expired`/`deadline` and `decision_time < E`.
- [ ] Implement `OrderCanceller` integration for non-terminal attempts, invalidating the lease under the order lock and preserving closing reason rules; ensure no Inventory call happens while holding the order lock.
- [ ] Implement the presenter contract with separate `status`/`reservationState`, public blocker and terminal reason, excluding internal blocker/reason/fingerprint fields.
- [ ] Add unit tables for evidence, E-B validation, terminal classification, deadline mismatch, gate and presenter.
- [ ] Add real-MySQL T4b tests for both origins and direct/worker shared path, with negative controls for tuple, lease, state, closing reason and early time.
- [ ] Add tests for late initial mandatory Get, Get never returning `deadlineMismatch`, immutable `F_R`, `ALREADY_RELEASED` with `EXPIRED`, deadline-mismatch audit, cancellation versus incident/deadline precedence, stale response after cancellation and no second reservation.
- [ ] Add boundary tests at exact `E` and lease equality.

#### Verification and acceptance gate

- [ ] All approved classification and terminal rules are enforced through real persistence.
- [ ] No premature terminal or early `Expired` can be written.
- [ ] The uniform terminal protocol is used by all terminal paths.
- [ ] Cancellation never calls Inventory under an order lock.
- [ ] Presenter contracts expose only approved public fields and no route is added.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders` passes.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F4 state machine, terminal evidence, cancellation behavior, test results and diff for review. Suggest a commit message. Do not start F5 until explicitly approved.

### F5: Recovery worker, UNKNOWN state machine, NOT_FOUND STABLE matrix, leases and sweeps

#### Description

Recover interrupted or inconclusive attempts without duplicate reservation effects. The worker performs at most one Inventory operation per claim cycle, uses the authoritative Get to resolve UNKNOWN states, distinguishes pending-Get from pending-Reserve attempts through the existing persisted `reservation_blocker`, preserves business closing decisions and applies the complete NOT_FOUND STABLE matrix. B51 runtime evaluation remains excluded.

#### Public contracts and invariants

**UNKNOWN/inconclusive representation**

- No persisted `UNKNOWN` terminal enum exists. Inconclusive evidence is a non-terminal tuple plus missing/untrusted proof:
  - `AwaitingPayment + Pending` with a persisted transient `reservation_blocker` (`unreachable` or `unknown_result`) from timeout/transport/unknown result/lock error or incomplete/incoherent response; this is the pending-Get case. `fingerprint_conflict` remains a separate incident state with no blind Reserve/Release.
  - For the exact valid tuple `status=AwaitingPayment AND reservation_state=Pending AND closing_reason IS NULL`, `reservation_blocker IS NULL` is a positive persisted marker with one meaning only: `ReserveStockBatch` is pending (initial execution/replay after creator loss, or deferred after eligible `NOT_FOUND_NOT_STABLE`). It does not mean "no operation", "no blocker" or "use Get".
  - No other flow may leave that exact `AwaitingPayment + Pending + reservation_blocker=NULL` tuple with a different meaning: any unresolved `ReserveStockBatch` result or any result requiring Get (including transport/timeout/5xx, incomplete/incoherent response or active evidence at/after `E`) persists a transient non-null blocker (`unreachable`/`unknown_result`) before yielding; any Get result that remains non-terminal Pending for another reason preserves the existing transient blocker; cancellation moves the attempt to `Releasing + Pending`, not `AwaitingPayment`. Only initial creation and the eligible `NOT_FOUND_NOT_STABLE` deferred-Reserve update leave this tuple with `reservation_blocker=NULL`.
  - `Releasing + Pending` and `Releasing + ReleasePending` never use the `reservation_blocker=NULL` rule to select Reserve: the NULL-to-Reserve rule is scoped exclusively to `AwaitingPayment + Pending + closing_reason IS NULL`. Their routing is fixed by the complete Releasing tuple:
    - `Releasing + Pending` (`closing_reason=cancelled` only) always routes to mandatory `GetReservationRequest` regardless of whether `reservation_blocker` is NULL or non-null, and never directly to Release or Reserve.
    - In `Releasing + ReleasePending`, `reservation_blocker IS NULL` is the positive known-hold marker: a complete valid hold requiring release was confirmed by Get or an approved local precondition, so the next claim executes `ReleaseReservationBatch` once with the persisted reason. A transient non-null blocker (`unreachable`/`unknown_result`) means the close outcome is unknown/inconclusive, so recovery is mandatory `GetReservationRequest`, never blind Release and never Reserve. `fingerprint_conflict` remains an incident with no blind Reserve/Release.
  - `Releasing + Pending` only with `closing_reason=cancelled` and unknown hold state.
  - `Releasing + ReleasePending` with confirmed known hold (`blocker IS NULL`) or unknown/inconclusive close outcome (`blocker IN {unreachable, unknown_result}`).
  - The existing persisted `reservation_blocker` column is the sole discriminator between pending-Get (`unreachable`/`unknown_result`) and pending-Reserve (`NULL`) for `AwaitingPayment + Pending`, and between known-hold release (`NULL`) and inconclusive-Get recovery (`unreachable`/`unknown_result`) for `Releasing + ReleasePending`; no new column, state, blocker value or business-state change is introduced.

**One operation per claim cycle**

- A claim cycle performs at most one cross-context Inventory call.
- A local precondition write may precede that single call, for example `AwaitingPayment + Active` at/after deadline persisting `ReleasePending + Releasing` followed by one Release call.
- If the single call is `GetReservationRequest` and it reveals a complete valid hold requiring release, the worker persists `Releasing + ReleasePending` with the existing/preserved closing reason and `reservation_blocker=NULL` as the known-hold marker conditionally under tuple/token guard, clears its lease under the same guard and sets `next_attempt_at = now` or immediate equivalent. It does not issue the mutating Release call in the same cycle.
- The next claim for that known hold (`Releasing + ReleasePending + reservation_blocker IS NULL`) issues `ReleaseReservationBatch` once with a new lease token, the persisted `R`, deadline and closing reason; tuple and lease guards remain on every write and zero rows means reread authoritative state and never reuse the old token. A valid `HOLD_ACTIVE` keeps `ReleasePending + blocker=NULL` known-hold state, clears the lease under tuple/token guard and schedules retry at the applicable deadline/backoff. Any unresolved/inconclusive Release result (`UNKNOWN`, timeout, lock timeout, transport/5xx, incomplete/incoherent response) persists a transient non-null `reservation_blocker` (`unreachable`/`unknown_result`) under tuple/token guard, clears the lease and schedules retry; the next claim then uses mandatory Get, never blind Release and never Reserve.
- If the single call is `GetReservationRequest` and it returns `NOT_FOUND NOT_STABLE` for an open `AwaitingPayment + Pending` with a transient blocker before `E` and no closing decision (the only case eligible to recover by reserving), the worker does not issue `ReserveStockBatch` in that cycle. It persists `reservation_blocker=NULL` under the corresponding tuple/token guard as the persistent pending-Reserve marker, preserves evidence/precondition, clears its lease, and sets `next_attempt_at=E` (no generic backoff and no same-cycle retry; v15 §1.9 rejects retry before deadline for `NOT_FOUND NOT_STABLE`). The non-terminal business tuple remains `AwaitingPayment + Pending`; `closingReason`, deadline, fingerprint, lines and identities are unchanged.
- The next claim is eligible at/after `E` because `next_attempt_at=E`; it acquires a new lease token and selects `ReserveStockBatch` once as its single Inventory call because the tuple is `AwaitingPayment + Pending` with `reservation_blocker IS NULL`, reusing exactly the same `R`, all original reservation IDs, immutable `F_R`, original deadline `E` and original lines; it never generates a new identity or fingerprint and never routes this state back to Get. Tuple and lease guards apply to both writes; zero rows means reread authoritative state and never reuse the old token. This deferred `ReserveStockBatch` is an idempotent recovery/uncertainty-resolution call, **not** an attempt to obtain a reservation after expiry: it carries the original deadline `E`, Inventory evaluates its post-lock database clock against that same `E`, and therefore at/after `E` the normal result is `DEADLINE_PASSED` with no hold created. It never extends `E`, creates a new reservation or asks for post-expiry availability. Its result is classified by the shared F4 evidence rules: normal `DEADLINE_PASSED` follows E-A with the Orders post-lock `decision_time >= E` gate to `Expired + None`/`closingReason=deadline` (or remains non-terminal without early terminal if `decision_time < E`), while any replay of an original hold created before `E` follows E-B/late-initial mandatory-Get rules and never writes `Active` at/after `E` or creates a new reservation.
- Operation routing by the full tuple and existing `reservation_blocker`:
  - `AwaitingPayment + Pending + closing_reason IS NULL`: `reservation_blocker IS NULL` selects `ReserveStockBatch`; `reservation_blocker IN {unreachable, unknown_result}` selects `GetReservationRequest`; `fingerprint_conflict` is an incident with no blind Reserve/Release. The NULL-to-Reserve rule applies to no other status/reservation_state combination.
  - `AwaitingPayment + Active` at/after `E`: the approved local precondition write may persist `Releasing + ReleasePending` with `reservation_blocker=NULL` known-hold marker and then execute the cycle's single `ReleaseReservationBatch` call; never Reserve.
  - `Releasing + Active` with valid closing reason: confirmed known hold; the worker may local-precondition to `Releasing + ReleasePending` with `reservation_blocker=NULL` under tuple/token guard and issue the single `ReleaseReservationBatch` call, or defer it to the next cycle; never Reserve.
  - `Releasing + Pending` (`closing_reason=cancelled` only): always mandatory `GetReservationRequest` when claimed, regardless of whether `reservation_blocker` is NULL or non-null; never directly Release and never Reserve.
  - `Releasing + ReleasePending`: `reservation_blocker IS NULL` is the confirmed known-hold continuation and selects `ReleaseReservationBatch` as its single call; transient non-null `reservation_blocker IN {unreachable, unknown_result}` means inconclusive close outcome and selects mandatory `GetReservationRequest` (the transient value does not alter routing), never blind Release and never Reserve. No `Releasing` state ever interprets NULL as Reserve.
  - `reservation_blocker` is never used to encode business state; `closing_reason` remains the business close decision. `fingerprint_conflict` remains excluded from blind Reserve/Release. `reservation_attempt_count` follows the initiated-dispatch semantics below.
- If the single call is `ReserveStockBatch` or `ReleaseReservationBatch` and its result leaves the attempt unresolved or requiring Get, the same guarded update persists a transient non-null `reservation_blocker` (`unreachable`/`unknown_result`), clears the lease under tuple/token guard and schedules retry; no unresolved `ReserveStockBatch` ever commits `AwaitingPayment + Pending` with `reservation_blocker=NULL`, and no unresolved Release leaves `ReleasePending` with NULL known-hold marker. For `AwaitingPayment + Pending`, only initial creation and the eligible Get `NOT_FOUND_NOT_STABLE` branch leave `reservation_blocker=NULL` as the pending-Reserve marker; all other non-terminal Pending outcomes of Get preserve the existing transient blocker. For `Releasing + ReleasePending`, only complete valid known-hold evidence may leave or write `reservation_blocker=NULL`; all inconclusive inspections preserve a transient non-null blocker.

**`reservation_attempt_count` initiated-dispatch semantics**

- Keep the existing column and schema. `reservation_attempt_count` counts persisted Inventory call initiations (dispatched attempts), not proven Inventory receipts or executions, and is not the B51 progress proof.
- Immediately before invoking Inventory for the cycle's selected single operation (`GetReservationRequest`, `ReserveStockBatch` or `ReleaseReservationBatch`), commit one guarded local increment under the full tuple and current lease-token guard; only a 1-row increment allows the adapter call, and 0 rows aborts dispatch without calling Inventory and rereads authoritative state without reusing the token. The increment is one per dispatch, never for a claim that performs no Inventory call, lease acquire/clear/rotation, blocker marker/reset, result persistence, known-hold/deferred-Reserve persistence, scheduling/backoff or same-cycle internal writes.
- This ordering makes the two crash windows explicit: a crash before the increment commits produces neither committed count nor dispatched call; a crash after the increment commits but before/while the request is sent counts one initiated attempt even if Inventory never received it; a crash after Inventory executed the operation but before result persistence already counts that one dispatch, and a later retry counts a new initiated attempt while reusing the same `R` idempotently. Therefore absence of a count never proves no request was attempted, and presence does not prove execution; idempotency of `R` remains the guarantee against duplicate reservation effects.

**Mandatory Get flow for inconclusive states**

1. On claim of an inconclusive tuple requiring Get — `AwaitingPayment + Pending` with `reservation_blocker` in `{unreachable, unknown_result}`, `Releasing + Pending` (`closing_reason=cancelled` only) regardless of blocker, or `Releasing + ReleasePending` with transient non-null `reservation_blocker` in `{unreachable, unknown_result}` — call `GetReservationRequest(R, E)` using the persisted `reservationRequestId`, deadline and immutable expected parameters. Never generate a new `R`, reservation IDs or fingerprint. The NULL-to-Reserve rule is scoped exclusively to the full tuple `status=AwaitingPayment AND reservation_state=Pending AND closing_reason IS NULL`; it never applies to `Releasing + Pending` or `Releasing + ReleasePending`, which are never routed to Reserve. Known-hold `Releasing + ReleasePending` with `reservation_blocker IS NULL` continues to its approved next-cycle Release, not Get.
2. Classify:
   - FOUND active and valid, `decision_time < E`: open `AwaitingPayment + Pending` writes `Active`, clears its blocker and lease under tuple/token guard and sets `next_attempt_at=E`; a closing-decided attempt persists `Releasing + ReleasePending` with preserved closing reason and `reservation_blocker=NULL` known-hold marker under tuple/token guard, clears the lease under the same guard, sets `next_attempt_at=now`/immediate and defers mutating Release to the next cycle; never Reserve.
   - FOUND all expected lines active, `decision_time >= E`: never write `Active`; persist `Releasing + ReleasePending` with `reservation_blocker=NULL` known-hold marker under tuple/token guard, clear the lease under the same guard and set `next_attempt_at=now`/immediate; preserve existing `closingReason`: absent becomes `deadline`; `cancelled` is preserved with cancellation precedence; `incident`, `explicit` or `integrity` is preserved and never overwritten with `deadline`; defer Release to the next cycle with the same `R` and no new reservations.
   - FOUND all terminal valid E-B: run all 11 checks, compatibility, `deadlineMismatch`, rule-0 gate and §5.3 classification using existing `closingReason`. Incomplete/mixed/incoherent remains non-terminal with incident/backoff, preserving the tuple and blocker, clearing the lease under tuple/token guard and scheduling `next_attempt_at` with backoff.
   - FOUND `REJECTED`/`DEADLINE_PASSED`: E-A classification per the explicit block below; cancellation and incident/integrity/stock_rejected precedence apply before outcome rules, and `Expired` is only written under the post-lock `decision_time >= E` gate.
   - FOUND incomplete/mixed/unknown, absent/mismatched fingerprint/stored deadline, invalid deadline mismatch, null outcome, or Get UNKNOWN/timeout/lock timeout: no terminal or state mutation beyond scheduling/evidence/incident; preserve tuple, existing blocker/last error, clear the lease under tuple/token guard, set `next_attempt_at` with backoff and keep the same `R`.
   - NOT_FOUND NOT_STABLE: no absence proof and no terminal. Only an open `AwaitingPayment + Pending` with a transient blocker before E with no closing decision is eligible for reserve recovery; in that case this Get cycle must not call `ReserveStockBatch`. Persist `reservation_blocker=NULL` as the pending-Reserve discriminator and needed state/precondition, clear the lease under tuple/token guard, and set `next_attempt_at=E`; at/after E the next claim selects `ReserveStockBatch` once with the exact same `R`, all original reservation IDs, immutable `F_R`, original deadline and order lines. Closure/releasing states never invoke Reserve; for `Releasing + Pending` or `Releasing + ReleasePending`, NOT_FOUND NOT_STABLE writes no terminal, never clears/uses the NULL-as-Reserve rule, preserves their blocker (including the transient non-null blocker that keeps inconclusive ReleasePending on Get), clears the lease under tuple/token guard, schedules a later attempt without same-cycle retry and retains their mandatory Get routing. `AwaitingPayment + Pending` with `reservation_blocker IS NULL` never re-enters Get.
   - NOT_FOUND STABLE: apply the matrix below.

**FOUND `REJECTED`/`DEADLINE_PASSED` classification (E-A)**

`GetReservationRequest` returns E-A without `originalReleaseReason` or `deadlineMismatch`. Apply §5.3 precedence before any outcome rule; invalid/missing/unsupported tuples stay `UNKNOWN` with no terminal.

- Cancellation first (rule 1): existing `closingReason=cancelled` writes `Cancelled + None`, preserves `closingReason=cancelled`, and does not require Orders `decision_time >= E`; never `Expired` or `Failed`.
- Incident/integrity/rejection precedence next (rule 2): existing `closingReason=incident`/`stock_rejected` or the approved explicit/integrity incident-handling branch classifies `Failed(incident)`/`Failed(stock_rejected)` with incident audit as applicable, preserves the closing reason and never writes `Expired`.
- `REJECTED` (rule 4, when rules 1/2 do not apply): terminal `Failed(stock_rejected) + None`, independent of the Orders deadline; from `AwaitingPayment + Pending` with no closing reason, set `closingReason=stock_rejected`; public `reason=stock_rejected`. It does not wait for or require `decision_time >= E`.
- `DEADLINE_PASSED` (rules 5/5b, when rules 1/2 do not apply):
  - Explicit case `AwaitingPayment + Pending` with no `closingReason`: there is no `Expired` from the Get result alone. Use the uniform terminal protocol for any terminal write: lock the attempt row, read independent post-lock `decision_time`, and apply the conditional update. If `decision_time >= E`, the same conditional update writes `Expired + None`, sets `closingReason=deadline` from `NULL` (guarding `closing_reason IS NULL`), includes `reservation_deadline <= :decision_time`, preserves/records `originalReleaseReason=null`, and exposes public `reason=expired`. If `decision_time < E`, do not write `Expired` or set `closingReason`: remain `AwaitingPayment + Pending` with no closing reason, preserve the existing transient `reservation_blocker` (never clear to NULL), record the clock discrepancy, clear the lease under tuple/token guard, set `next_attempt_at=E`, and re-evaluate by Get when the Orders clock reaches `E`. A concurrent cancellation wins because it changes the guarded tuple, and invalidates the write (0 rows: reread, never reuse token).
  - `Releasing + Pending` (`closingReason=cancelled` only) follows rule 1 and is `Cancelled + None` regardless of the clock. `Releasing + ReleasePending` with `closingReason=deadline` writes `Expired + None` only when post-lock `decision_time >= E` (preserving `deadline`); when `< E`, write no terminal, preserve `ReleasePending`/`deadline` and the transient non-null blocker, record discrepancy, clear the lease under tuple/token guard and schedule retry at `E`. With `cancelled`/`incident`/etc., precedence rules apply and it never becomes `Expired`.

**NOT_FOUND STABLE exact matrix**

E-A has no `originalReleaseReason`; classification follows §5.3 and preserves existing `closingReason`. Clock checks apply only to `Expired`.

| Current attempt state | Existing `closingReason` | Orders `decision_time` | Required result/action |
|---|---|---|---|
| `AwaitingPayment + Pending` | none | `< E` | No terminal (rule 5b). Preserve `Pending` and the existing transient blocker, record clock discrepancy, clear lease under tuple/token guard, set `next_attempt_at = E` and retry by Get at E; never clear blocker to NULL or call Reserve from stable absence. |
| `AwaitingPayment + Pending` | none | `>= E` | Terminal `Expired + None`, persist `closingReason=deadline`, public `reason=expired` (rule 5). |
| `Releasing + Pending` | `cancelled` (only allowed value) | any | Terminal `Cancelled + None`, preserve `closingReason=cancelled`, public `reason=cancelled` (rule 1). Cancellation does not require Orders `>= E`. |
| `Releasing + ReleasePending` | `cancelled` | any, including `>= E` | Terminal `Cancelled + None`, cancellation precedence rule 1; never `Expired`. |
| `Releasing + ReleasePending` | `deadline` | `< E` | No terminal (rule 5b). Preserve `ReleasePending` and the transient non-null blocker, record discrepancy, clear lease under tuple/token guard, set `next_attempt_at = E`; never early `Expired` or Reserve. |
| `Releasing + ReleasePending` | `deadline` | `>= E` | Terminal `Expired + None`, preserve `closingReason=deadline`, public `reason=expired` (rule 5). |
| `Releasing + ReleasePending` | `incident` | any | Terminal `Failed(incident) + None`, preserve `closingReason=incident`, public `reason=incident` (rule 2); never `Expired`. |
| `Releasing + ReleasePending` | `explicit` | any | Block 01 does not originate this value; if already persisted, preserve it, classify `Failed(incident) + None` with incident audit under integrity/incident branch rule 2, never rewrite to deadline/Expired. |
| `Releasing + ReleasePending` | `integrity` | any | Preserve value; classify `Failed(incident) + None` with incident audit under integrity/incident branch rule 2; never `Expired`. |
| Any state asserting `Active`, impossible close/invariant, `Releasing + Pending` with non-`cancelled` reason, `Releasing + ReleasePending` without valid close, or otherwise inconsistent tuple | invalid/missing/unsupported | any | `UNKNOWN`/incident: no terminal and no state/reservation mutation; retain authoritative tuple and retry/runbook as applicable. |

Cancellation always precedes deadline when `closingReason=cancelled`. For E-A `DEADLINE_PASSED`, `Expired` is produced only when the Orders post-lock `decision_time` is `>= E` and no higher-priority rule applies; from `AwaitingPayment + Pending` with no closing reason, the terminal write sets `closingReason=deadline`, while `decision_time < E` never produces `Expired`. Incident/integrity/explicit closing never becomes `Expired`. Stable absence is E-A and never requires `ReserveStockBatch`; only the earlier NOT_FOUND NOT_STABLE eligibility path may schedule Reserve for the next claim with the exact same identity and fingerprint.

#### Tasks

- [ ] Implement the recovery claim with `FOR UPDATE SKIP LOCKED`, new worker lease token, valid-lease protection and backoff scheduling; pure claim acquisition, lease changes and backoff with no dispatched Inventory call must not change `updated_at` or increment `reservation_attempt_count` (the guarded pre-dispatch increment applies only when the selected single call is actually initiated).
- [ ] Implement claim operation routing using the existing `reservation_blocker`, scoped by full tuple: only `AwaitingPayment + Pending + closing_reason IS NULL` with `reservation_blocker IS NULL` selects `ReserveStockBatch`; `AwaitingPayment + Pending` with `unreachable`/`unknown_result` selects mandatory `GetReservationRequest`; `Releasing + Pending` always selects mandatory Get regardless of blocker; `Releasing + ReleasePending` with confirmed known hold (`reservation_blocker IS NULL`) selects next-cycle Release, while transient non-null blocker means unknown/inconclusive close and selects mandatory Get; no Releasing state ever routes to Reserve; `Releasing + Active` known hold releases under the approved precondition; `fingerprint_conflict` remains incident with no blind Reserve/Release.
- [ ] Enforce the single meanings of `reservation_blocker=NULL` per tuple: for `AwaitingPayment + Pending + closing_reason IS NULL`, only initial creation and eligible `NOT_FOUND_NOT_STABLE` may persist it as pending-Reserve, while unresolved Reserve results or results requiring Get persist transient non-null and other non-terminal Pending Get outcomes preserve the transient blocker; for `Releasing + ReleasePending`, only complete valid known-hold evidence may persist it, while unresolved Release or inconclusive Get preserves/sets transient non-null and never leaves known-hold NULL.
- [ ] Implement the one-call-per-claim-cycle enforcement and state machine for all inconclusive tuples using the mandatory Get flow, with no Get loop for pending-Reserve or confirmed known-hold attempts, no blind Release for inconclusive close, and no Reserve diversion for Releasing states.
- [ ] Implement pre-Get/local precondition writes only when necessary and preserve tuple/lease conditional guards on every write.
- [ ] Implement the Get-discovered-hold branch: persist `Releasing + ReleasePending` with preserved closing reason and `reservation_blocker=NULL` known-hold marker under tuple/token guard, clear lease under the same guard and schedule immediate next attempt; do not call Release in the same cycle.
- [ ] Implement next-cycle Release from confirmed known hold (`ReleasePending + blocker=NULL`) with a new lease token and never reuse a zero-row token; classify terminal/HOLD_ACTIVE outcomes, and on unresolved/inconclusive Release persist transient non-null blocker, clear lease under guard and route next claim to Get.
- [ ] Preserve existing `closingReason` on late-initial discovery when all lines are active at/after E: absent becomes `deadline`; `cancelled`, `incident`, `explicit` and `integrity` remain unchanged.
- [ ] Implement the complete NOT_FOUND STABLE classification matrix exactly as specified, including early pending retry, deadline before/after E, cancellation precedence, incident/explicit/integrity handling and invalid tuple behavior.
- [ ] Implement FOUND REJECTED/DEADLINE_PASSED E-A classification per §5.3, including the explicit AwaitingPayment + Pending/no-closingReason DEADLINE_PASSED post-lock gate: >= E writes Expired + None and sets closingReason=deadline under the guarded conditional update; < E preserves Pending/absence of closing reason/transient blocker, records discrepancy, clears lease under tuple/token guard and schedules E; REJECTED yields Failed(stock_rejected) independent of clock; cancellation and incident precedence are preserved.
- [ ] Implement Get-cycle NOT_FOUND NOT_STABLE handling for open AwaitingPayment + Pending with transient blocker before E and no closing decision: persist `reservation_blocker=NULL`, required state/precondition and `next_attempt_at=E`, clear lease under tuple/token guard, and do not call Reserve in the same cycle; for Releasing tuples write no terminal, preserve their blocker/known-hold distinction, clear lease under tuple/token guard, schedule later retry and retain mandatory Get for inconclusive recovery, never Reserve.
- [ ] Implement next-claim ReserveStockBatch execution at/after E only for the exact `AwaitingPayment + Pending + closing_reason IS NULL + reservation_blocker IS NULL` tuple as the cycle's single Inventory call under a new lease token, reusing exact R, all original reservation IDs, immutable F_R, original deadline and original lines; no new identity and no Reserve from closure/releasing states or the `unreachable`/`unknown_result`/`fingerprint_conflict` paths.
- [ ] Implement that deferred ReserveStockBatch explicitly as an idempotent recovery/uncertainty-resolution call with the original deadline E, never as an attempt to secure a reservation after expiry: Inventory evaluates its post-lock clock against E, so the normal result at/after E is DEADLINE_PASSED with no hold; classify it through F4 (E-A post-lock gate to Expired + None with closingReason=deadline when decision_time >= E; no early terminal otherwise), never extend E, create a hold or write Active.
- [ ] Preserve `reservation_attempt_count` as a persisted initiated-dispatch counter without schema changes: commit exactly one guarded `+1` under tuple/current lease-token guard immediately before each dispatched Get, ReserveStockBatch or ReleaseReservationBatch, allow the call only on 1 row, and never increment for pure claim/no-call, lease, blocker marker/reset, result or known-hold/deferred-Reserve persistence, scheduling/backoff or same-cycle writes; document that it counts initiated attempts, not proven receipt/execution, and relies on R idempotency for effect safety.
- [ ] Ensure closure/releasing states never issue Reserve and recovery never creates new reservation identities or a new fingerprint.
- [ ] Ensure the worker never writes or modifies HTTP idempotency and never creates a second reservation.
- [ ] Implement a thin scheduling/console invocation of F2 `ExpireReservationBatch` only; no B51 runtime evaluator/query/table/alert path.
- [ ] Add tests for claim contention, lease expiry/takeover, crash recovery, backoff, HTTP-equivalent versus worker race and token guards.
- [ ] Add complete NOT_FOUND STABLE matrix tests including early pending retry, deadline before/after E, cancelled precedence, incident/explicit/integrity, invalid tuples and no Reserve on stable absence.
- [ ] Add late-initial Get tests proving preservation of cancelled/incident/explicit/integrity closing reasons and no deadline overwrite.
- [ ] Add one-call-cycle tests: Get discovers hold, `ReleasePending` + `reservation_blocker=NULL` known-hold persisted, lease cleared under tuple/token guard, next attempt immediate, no Release in the same cycle; next claim invokes Release once under new lease/token guard and classifies outcome; unresolved Release persists transient non-null blocker and next claim uses mandatory Get, never blind Release/Reserve. Get returns NOT_FOUND NOT_STABLE in eligible open state: no Reserve in the same cycle, `reservation_blocker=NULL` persisted, lease cleared under guard, `next_attempt_at=E`; next claim at/after E invokes ReserveStockBatch once (not Get) under a new token, reusing exact R, IDs, F_R, deadline and lines without new identity.
- [ ] Add deferred ReserveStockBatch tests proving the at/after-E call sends original `E`, under a normal post-lock Inventory clock receives `DEADLINE_PASSED` without creating a hold and classifies through E-A (`Expired + None`/`closingReason=deadline` when orders decision_time >= E; no early terminal otherwise); it never extends E, asks for post-expiry availability, writes `Active`, creates a new identity or creates a second reservation.
- [ ] Add routing tests proving pending-Get (`unreachable`/`unknown_result`), pending-Reserve (`NULL`) and known-hold (`ReleasePending + NULL`) are distinguished only by full tuple with no new column/state/value; assert eligible open NOT_FOUND NOT_STABLE deferred marker cannot re-enter Get, Pending+NULL never calls Get, Releasing+Pending with NULL or non-null blocker always calls Get, Releasing+ReleasePending known-hold NULL calls Release, inconclusive ReleasePending non-null calls Get, and no Releasing state with NULL or non-null blocker ever calls Reserve.
- [ ] Add invariant tests for the single meanings of `reservation_blocker=NULL`: for `AwaitingPayment + Pending`, initial creation and eligible NOT_FOUND NOT_STABLE are the only origins, unresolved Reserve and Get outcomes requiring Get never leave NULL, other non-terminal Pending Get outcomes preserve transient blocker, cancellation moves to Releasing+Pending; for `Releasing + ReleasePending`, only complete known-hold evidence leaves NULL, unresolved Release/Get preserve or set transient non-null, and NULL never selects Reserve.
- [ ] Add `reservation_attempt_count` initiated-dispatch tests: guard allows the call only after committing exactly one `+1` before dispatch; pure claim/no-call, lease acquire/clear, blocker reset/marker, result/known-hold/deferred-Reserve persistence, schedule/backoff and same-cycle writes add zero; Get/Reserve/Release dispatch each add exactly one. Include crash-window tests: crash before increment commit means no dispatch/count; crash after increment commit before send leaves one initiated count without execution; crash after Inventory execution before result persistence counts one dispatch and retry counts a new dispatched attempt while same `R` prevents duplicate effects; no test or contract claims the counter proves Inventory receipt/execution.
- [ ] Add open-before-E Reserve tests asserting exact same `R`, reservation IDs and immutable `F_R` without new identity, and only from the next claim after the Get cycle at/after E.
- [ ] Add FOUND REJECTED/DEADLINE_PASSED classification tests, including AwaitingPayment + Pending with no closingReason and DEADLINE_PASSED: post-lock decision_time >= E writes Expired + None with deadline guard; < E writes no terminal/no closingReason, records discrepancy and schedules E; cancellation precedence and incident/integrity precedence; REJECTED writes Failed(stock_rejected) without clock gate; invalid tuples remain UNKNOWN.
- [ ] Add recovery tests proving no second reservation, cancellation never reserves, and T4b worker path remains shared with the direct path.
- [ ] Add runtime invariant tests `UpdatedAtNotTouchedByClaimTest`, `AttemptCountNotIncrementedByClaimTest` and `NoAlertPathTerminalizesOrReleasesTest`.

#### Verification and acceptance gate

- [ ] Every UNKNOWN/inconclusive state requiring Get follows the mandatory Get flow and has a defined outcome; pending-Reserve (`AwaitingPayment + Pending + closing_reason IS NULL` with `reservation_blocker IS NULL`) routes directly to `ReserveStockBatch`, and confirmed known hold (`Releasing + ReleasePending + reservation_blocker IS NULL`) continues to next-cycle Release.
- [ ] NOT_FOUND STABLE and FOUND REJECTED/DEADLINE_PASSED E-A classification obey §5.3 exactly, including post-lock decision_time gates, cancellation precedence and preserved closing reasons, with explicit lease clearing under tuple/token guard and backoff/E scheduling on every non-terminal branch.
- [ ] The existing persisted `reservation_blocker` distinguishes pending-Get (`unreachable`/`unknown_result`) from pending-Reserve (`NULL`) only for `AwaitingPayment + Pending + closing_reason IS NULL`: eligible NOT_FOUND NOT_STABLE clears the blocker, clears the lease under tuple/token guard and sets `next_attempt_at=E`; the next claim at/after E executes ReserveStockBatch once instead of Get, with no new column, state or blocker value. For `Releasing + ReleasePending`, NULL is only confirmed known hold and continues to Release, while transient non-null means inconclusive close and mandates Get; unresolved Release sets/preserves the transient blocker.
- [ ] No other flow leaves `AwaitingPayment + Pending + closing_reason IS NULL + reservation_blocker=NULL` with a different meaning; unresolved Reserve results persist a transient non-null blocker, non-terminal Pending Get outcomes preserve it, no Releasing state ever selects Reserve regardless of NULL/non-null blocker, `Releasing + Pending` always retains mandatory Get, and `Releasing + ReleasePending` retains mandatory Get for inconclusive recovery.
- [ ] At most one Inventory call occurs per claim cycle, including Get -> NOT_FOUND NOT_STABLE deferring ReserveStockBatch to the next claim at/after E and Get-discovered hold deferring ReleaseReservationBatch to the next claim.
- [ ] Deferred ReserveStockBatch at/after E is explicitly an idempotent recovery/uncertainty-resolution call with the original deadline E, not an attempt to secure a reservation after expiry: normal post-lock `DEADLINE_PASSED` creates no hold and enters E-A with the Orders post-lock gate; no expiry extension, new identity, `Active` write or extra reservation occurs.
- [ ] Leases, backoff and token guards prevent duplicate effects; every non-terminal/backoff branch clears its lease under tuple/token guard and schedules `next_attempt_at`; no second reservation is created; worker never writes HTTP idempotency.
- [ ] `reservation_attempt_count` remains schema-compatible and is defined as a persisted initiated-dispatch counter: exactly one guarded `+1` committed immediately before an actually dispatched Get/Reserve/Release call and zero for pure claim/no-call, lease, blocker marker/reset, result/known-hold/deferred-Reserve persistence, scheduling/backoff or same-cycle writes; documentation/tests state it counts initiated attempts, not proven receipt/execution, and `R` idempotency remains the effect-safety guarantee across crash windows.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Integration/Inventory` passes.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without baseline changes.
- [ ] STOP. Present the F5 recovery matrix evidence, lease/backoff tests, test results and diff for review. Suggest a commit message. Do not start F6 until explicitly approved.

### F6: Integration closure, T1-T4b translation and quality gate

#### Description

Replace or extend probe-derived tests with real application integration tests and prove all approved Block 01 boundaries through real MySQL/InnoDB. Close with the full quality gate and traceability from the v15 design to passing tests.

#### Public contracts and test surfaces

**Created/replaced integration suites**

- Extend/replace probe-derived tests under `tests/Integration/Inventory/Application/Coordination/` and add Orders coordination suites under `tests/Integration/Orders/Application/Coordination/`.
- Use real handlers/adapters, `pcntl_fork`, independent connections, reconnect in children, real lock contention and observed `performance_schema.data_lock_waits`.
- Cross-cutting coverage for late initial same `R`, E-B/compatibility, immutable `F_R`/deadlineMismatch, exact NOT_FOUND STABLE matrix, closingReason preservation, one-call cycle, canonical first-response winner/loser/invariant, fixed 24-hour retention/expired-unpurged/post-purge, worker never-writes, cancellation/expiry/B46, snapshot/price provisioning, and absence of routes/tokens/flags.
- B51 Block 01 coverage: runtime invariant tests plus optional test-side simulated-sample semantic tests; add `NoB51RuntimeEvaluatorTest` asserting no evaluator/query/sample table/dedup store/alert infrastructure and `NoPublicCheckoutRoutesTest` asserting no public checkout routes/tokens/flags or recovery routes.

**Isolation contract and evidence boundary**

- Implementation compliance: the implementation must respect the isolation contract defined in the design (including explicit `READ COMMITTED` where specified for the authoritative Get). This is an implementation requirement, not an acceptance requirement to prove effective isolation of actor connections.
- Preserved experimental evidence: the v15.2 experimental battery remains valid as evidence of real coordination, locks and waits. Preserve its documented limitation `actor_isolation_effective_demonstrated=false`; do not invalidate it or demand a retroactive additional test to accept it.
- New application tests: T1-T4a/T4b and cross-cutting suites validate the implemented application handlers/adapters and contracts on real MySQL/InnoDB. Their results are distinct from the preserved v15.2 experimental evidence.

#### Tasks

- [ ] Translate and activate the full T1-T4a application integration battery on real MySQL/InnoDB through real handlers/adapters. The implementation must respect the isolation contract defined in the design (explicit `READ COMMITTED` where specified for the authoritative Get); the tests validate application behavior and contract compliance, not a new demonstration of effective actor-connection isolation.
- [ ] Implement T4b real-MySQL tests for both origins and direct/worker shared protocol, including lock-wait-crosses-deadline and all negative controls.
- [ ] Use real persistence/handler/application tests for Block 01 acceptance; do not claim application acceptance from raw SQL probes or mocked locks. Existing v15.2 probe evidence remains valid experimental coordination/locking evidence under the preserved limitation.
- [ ] Add cross-cutting regression suites for every approved v15/v4.1 contract and all named tests in the phase lists.
- [ ] Add tests asserting the Block 01 snapshot boundary: order capture, attempt copy validation, no repricing, no backfill, missing-price rejection and deployment seed separation.
- [ ] Add tests asserting no public checkout route, no guest token/auth guard, no checkout feature flag and no public recovery route.
- [ ] Add `NoB51RuntimeEvaluatorTest` and retain only approved runtime invariants and optional test-side simulated-sample semantic tests.
- [ ] Verify migration up and down paths on real MySQL for all new migrations, including additive nullable compatibility for legacy rows.
- [ ] Run the complete test suite, ECS and PHPStan/Larastan without new baseline entries.
- [ ] Review the complete diff for out-of-scope surfaces, legacy behavior preservation and untouched approved exclusions.
- [ ] Produce traceability from v15 requirements, invariants and acceptance criteria to passing tests and phase evidence.
- [ ] Ensure no Block 02, Payments, Stripe, line replacement or extra commit/push occurs under this plan.

#### Execution gates

- [ ] Relevant tests pass after each phase and the full T1-T4b application integration battery passes on final code.
- [ ] Implementation respects the approved isolation contract; the v15.2 limitation `actor_isolation_effective_demonstrated=false` remains recorded and is not converted into a new acceptance criterion for effective actor-connection isolation.
- [ ] `php vendor/bin/phpunit` passes.
- [ ] `php vendor/bin/ecs check` passes.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes with no new baseline entries.
- [ ] Real MySQL migration up/down verification passes.
- [ ] Final diff review confirms no out-of-scope surface and untouched baseline.
- [ ] Traceability from v15 criteria to passing tests is complete.
- [ ] STOP. Present the final Block 01 evidence, full suite results, quality-gate results, traceability, exclusions audit and diff for review. Suggest a commit message and wait for explicit approval before any action beyond this plan.

## Out-of-scope reminders and open items

- Buyer snapshot and guest access fields are excluded from Block 01; B7 secure guest access remains open.
- Full public HTTP route tests for `POST/GET /orders/{orderId}/checkout` wait for B7 and Block 02; Block 01 validates application/presenter/persistence contracts only.
- Line replacement (§8.2) remains proposed and outside Block 01.
- Near-deadline confirmation validity/grace belongs to Block 02; Block 01 uses strict `decision_time < expiresAt` for activation/expiry decisions.
- Legacy individual reservations remain unswept with `request_id = NULL`; extending them requires a separate approved scope decision.
- B51 runtime evaluator/query, sample tables, deduplication and external alert infrastructure are excluded.

## Next step

Wait for explicit approval of this Task008 Block 01 plan, then implement only phase F0 and stop for review.

Plan supported by Turbotuga (🐢 💨), the mascot of [Codely](https://codely.com).
