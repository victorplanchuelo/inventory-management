# Orders Domain and Application Foundation — final context

- Checkpoint date: 2026-12-10
- Branch: `feature/stockflow-foundation`
- Delivered commits:
  - `1b644dc` `feat(orders): create pending orders through the orders api`
  - `a905639` `feat(orders): retrieve orders by identifier`
  - `855f667` `feat(orders): cancel pending orders with a row-locked transition`
  - `70277ad` `docs(orders): document lifecycle and record Task007 delivery`
  - `b9ad4e3` `docs(orders): correct Task007 delivery traceability`
  - the verification commit that adds this file and marks the task `Verified`
- Delivery: all phases committed and pushed to `origin/feature/stockflow-foundation`; no pull request has been created.
- Working tree: clean after the verification commit.
- Plan: `.agents/plans/2026_12_02-orders-domain-and-application-foundation/2026_12_02-orders-domain-and-application-foundation-plan.md`
- Task: `docs/tasks/007-orders-domain-and-application-foundation.md`
- Current state: **all four phases implemented, reviewed, committed and pushed; Task007 Verified.**

## Scope

Task007 implements the Orders MVP:

- Create, retrieve and cancel orders.
- Orders-owned aggregate, persistence, application use cases and HTTP adapters.
- Explicit lifecycle transitions with a confirmed-order cancellation guard.
- Row-locked cancellation with real lock-contention evidence.
- Documentation of the implemented lifecycle and delivery closure.

Out of scope and unchanged:

- Order confirmation as an application use case or endpoint.
- Inventory reservation, reservation release and Orders/Inventory coordination.
- Payment, Catalog, prices, currency, discounts, taxes and product variants.
- Orders integration events, Outbox records and consumers.
- Authentication, authorisation and request idempotency keys.
- Any transaction spanning Orders and Inventory.

OD-001 and OD-006 remain `Open` and block confirmation. OD-002 remains `Open` because no integration events or aggregate versions are introduced. OD-005 remains `Deferred`; `ProductId` is an opaque UUID.

## Implemented phases

### Phase 1 — create order

- `Order` aggregate with `OrderLines` composition.
- Duplicate `ProductId` lines consolidated by summing quantities; the first occurrence determines the position.
- `Quantity::MAX = 1_000_000`, enforced in the Domain, the API and the SQL `CHECK`.
- `POST /orders` returns `201`, `Location: /orders/{orderId}` and the consolidated order.
- `orders` and `orders_order_lines` migrations with status and quantity checks, technical line id, unique `(order_id, product_id)` and `(order_id, position)`.

### Phase 2 — retrieve order

- `GetOrderQueryHandler` returns `null` for a missing order.
- `GET /orders/{orderId}` returns `200` or the documented `404 application/problem+json`.
- Malformed identifiers are validated in the controller so Laravel never returns its HTML 404.

### Phase 3 — cancel order

- Explicit transition matrix: `Pending -> Confirmed`, `Pending -> Cancelled` and `Confirmed -> Cancelled`; `Cancelled` is terminal.
- `Order::confirm()` and `Order::cancel()` record `OrderConfirmedDomainEvent` and `OrderCancelledDomainEvent` in memory only.
- `OrderCanceller` opens one transaction with a single attempt, loads the order with `searchForUpdate()` (requires an active transaction and uses `SELECT ... FOR UPDATE`) and persists with `save()`.
- `POST /orders/{orderId}/cancel` returns `200`, `404 order_not_found`, `409 invalid_order_transition` or `409 order_cancellation_requires_reservation_release`.
- `save()` updates only `status` and `updated_at`; an unchanged status is a no-op and a missing row is `OrderNotFoundException`.
- The concurrency test holds the order row from a third connection, observes both workers waiting in `performance_schema` and then releases the lock; exactly one cancellation is effective. The test fails if `lockForUpdate()` is removed.

### Phase 4 — documentation and delivery closure

- New `docs/architecture/orders-domain-and-lifecycle.md`.
- Updated `docs/README.md`, `docs/architecture/domain-model.md`, `docs/architecture/open-decisions.md`, `docs/project/requirements.md`, `docs/tasks/README.md`, the Task007 specification and `docs/ai/implementation-log.md`.
- AC-06 documented as partially covered: the repeated-cancellation policy is implemented; stock-release deduplication belongs to the future reservation-release task.

## Review rounds

The technical review produced three rounds before approval:

1. Concurrency proof: the original test executed the cancellations sequentially. It was replaced by a test with independent MySQL connections, a third connection holding the row lock, `performance_schema` observation and a real release. It fails when `lockForUpdate()` is removed.
2. `save()` semantics: affected-rows count cannot distinguish an unchanged update from a missing row. `save()` now reads the current status explicitly, treats an equal status as a no-op and throws `OrderNotFoundException` only when the row is absent. An integration test covers the no-op path without SUPER-privileged triggers.
3. Documentation traceability: the confirmation paragraph was rewritten as a future responsibility, the obsolete plan next step was replaced, the push status was corrected, and `70277ad` was recorded as the phase-4 commit.

The technical review was approved on 2026-12-10.

## Verification evidence

- Orders suite: 180 tests, 817 assertions.
- Full suite: 866 tests, all passing.
- PHPStan `--no-progress --memory-limit=1G`: no errors, baseline unchanged.
- ECS: no errors on every changed path.
- Concurrency: real MySQL, independent connections, observed row-lock contention, one effective transition.
- No `Manager\Inventory` namespace, Inventory table, Eloquent model or repository reference exists in Orders production code.

## Deliberate exclusions and future work

- Order confirmation and Inventory reservation coordination remain blocked by OD-001 and OD-006.
- Reservation release and AC-06 stock-release deduplication belong to a future reservation-release task.
- Orders integration events and Outbox publication require a separate design.
- Order line modification, listing, search, reporting and deletion are not implemented.
- No further push or pull request is created without explicit approval.
