# Orders Domain and Lifecycle

> **Evolution note (Task008):** This document describes the Task007 MVP as implemented. Task008 extends it with guest checkout, `CheckoutAttempt`, price snapshots, buyer snapshot, secure access, confirmed-order cancellation and a governed line-modification policy (ADR 006). Where they conflict, Task008 documents prevail: `docs/architecture/guest-checkout-and-payments.md` and `docs/tasks/008-guest-checkout-payments-and-orders.md`. The line-replacement implementation contract recorded there (§7) remains **proposed pending approval**; the immutability rules below remain in force until that approval.

This document describes the Orders model implemented by Task007: aggregate ownership, line rules, lifecycle, persistence, application use cases and HTTP contract.

It documents the MVP that exists in the repository. It does not introduce future capabilities.

## 1. Ownership and Boundaries

- Orders owns the `Order` aggregate, its domain rules, the `orders` and `orders_order_lines` tables and the `OrderRepository` adapter.
- Inventory owns stock, availability and reservations. Orders does not read Inventory tables, Eloquent models, repositories or domain classes.
- The Orders Inventory availability projection delivered by Task005 remains advisory and eventually consistent. It is not an authority for order creation or cancellation.
- No transaction spans Orders and Inventory.
- `ProductId` is an opaque UUID reference. Orders does not validate product existence and does not depend on Catalog.
- No Payment or Catalog capability is implemented.

## 2. Aggregate and Lines

`Order` is the Aggregate Root. It owns its `OrderId`, its `OrderLines` and its `OrderStatus`, and it protects every state transition.

The aggregate exposes behaviour, not mutable state. It has no public status setter.

### 2.1. Line identity and consolidation

- A line is identified exclusively by `ProductId` in the MVP.
- Duplicate `ProductId` lines are consolidated in the Domain by summing their quantities.
- The first occurrence of a `ProductId` determines the line position.
- At least one line is required.
- Quantities are strictly positive integers.
- Lines are immutable after creation. There is no add-line, update-line or remove-line behaviour.

### 2.2. Quantity maximum

`Manager\Orders\Domain\ValueObject\Quantity::MAX` is `1_000_000`. It is the single source of truth for the MVP limit.

Consolidation checks the running total against `Quantity::MAX` before each addition, so no overflow can occur. When the accumulated quantity would exceed the maximum, the Domain throws `OrderQuantityExceedsMaximumException` and persists nothing.

The SQL constraint on `orders_order_lines.quantity` uses the same literal:

```sql
CHECK (quantity >= 1 AND quantity <= 1000000)
```

Changing `Quantity::MAX` requires updating the Domain constant, the migration constraint, API validation and tests together.

## 3. Lifecycle

The implemented states are:

- `Pending` (`pending`)
- `Confirmed` (`confirmed`)
- `Cancelled` (`cancelled`)

Permitted transitions:

| Current state | Target state | Permitted |
|---|---|---|
| `Pending` | `Confirmed` | Yes |
| `Pending` | `Cancelled` | Yes |
| `Confirmed` | `Cancelled` | Yes |
| `Cancelled` | any | No |
| `Confirmed` | `Pending` | No |
| `Confirmed` | `Confirmed` | No |
| `Pending` | `Pending` | No |

- Every order created through the API starts in `Pending`.
- `Confirmed` is a domain state prepared for a future confirmation integration. No Task007 endpoint or application service can reach it.
- Cancelling a `Cancelled` order is rejected and leaves the state unchanged.
- `Cancelled` is terminal.
- Invalid transitions throw `InvalidOrderTransitionException`.

## 4. Domain Events

The aggregate records three internal domain events:

- `OrderCreatedDomainEvent` (`orders.order.created`) with `orderId` and `lines`.
- `OrderConfirmedDomainEvent` (`orders.order.confirmed`) with `orderId`.
- `OrderCancelledDomainEvent` (`orders.order.cancelled`) with `orderId`.

They implement `fromPrimitives()` and `toPrimitives()` symmetrically and never contain prices, currency, customer data, credentials or Inventory state.

Recording a domain event only adds it to the aggregate's in-memory event list. Orders does not dispatch, persist or publish these events. No Orders integration event or Outbox record exists in the MVP.

## 5. Application Use Cases

### 5.1. Create order

`OrderCreator::create()` generates the `OrderId` with the shared `UuidGenerator`, builds and validates the lines in the Domain, creates the order in `Pending` and persists it with `OrderRepository::add()` inside one transaction.

### 5.2. Retrieve order

`GetOrderQueryHandler` searches the aggregate and returns `null` when it does not exist. The API maps `null` to a 404 problem.

### 5.3. Cancel order

`OrderCanceller::cancel()`:

1. Opens an Orders transaction with `TransactionalSession` and exactly one attempt.
2. Loads the order with `OrderRepository::searchForUpdate()`, which requires an active transaction and locks the row.
3. Returns `OrderNotFoundException` when the order does not exist.
4. Rejects `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException` before any mutation.
5. Delegates `Pending -> Cancelled` to the aggregate.
6. Persists the status with `OrderRepository::save()`.
7. Returns the updated representation.

A second cancellation of a `Cancelled` order fails with `InvalidOrderTransitionException` and produces no second business effect.

Transactions use a single attempt. The MVP does not implement automatic retries and does not assume a retry policy from Inventory.

`save()` updates only `status` and `updated_at`, never inserts and never modifies lines. It checks the row explicitly: a missing order maps to `OrderNotFoundException`, while an unchanged status is treated as a no-op rather than as a missing row.

## 6. Persistence

Orders owns two tables.

### 6.1. `orders`

| Column | Type | Notes |
|---|---|---|
| `id` | `CHAR(36)` | Primary key |
| `status` | `VARCHAR(16)` | `CHECK` allows `pending`, `confirmed`, `cancelled` |
| `created_at` | `DATETIME` | UTC wall clock |
| `updated_at` | `DATETIME` | UTC wall clock |

There is no price, currency, discount, tax, variant, customer or product-description column, no aggregate version and no soft delete.

### 6.2. `orders_order_lines`

| Column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | Technical primary key, auto-increment |
| `order_id` | `CHAR(36)` | Foreign key to `orders.id`, cascade on delete |
| `product_id` | `CHAR(36)` | Opaque product reference |
| `quantity` | `BIGINT UNSIGNED` | Positive, at most `1000000` |
| `position` | `INT UNSIGNED` | 0-based line order |
| `created_at` | `DATETIME` | UTC wall clock |
| `updated_at` | `DATETIME` | UTC wall clock |

Constraints:

- Unique `(order_id, product_id)`.
- Unique `(order_id, position)`.
- Foreign key `order_id` with `CASCADE ON DELETE`.
- `CHECK (quantity >= 1 AND quantity <= 1000000)`.

The technical `id` exists only for persistence and is not exposed in the Domain or API. Lines are read ordered by `position`, so creation and retrieval preserve the same order.

### 6.3. Concurrency

`OrderRepository::searchForUpdate()` throws `LogicException` before any query when no transaction is active and reads the order with `SELECT ... FOR UPDATE`.

Concurrent cancellations are covered by an integration test that holds the order row from a third connection, observes both workers waiting on the lock through `performance_schema`, releases the lock and verifies that only one transition is effective. The test fails if `lockForUpdate()` is removed.

## 7. HTTP Contract

| Method | Path | Result |
|---|---|---|
| `POST` | `/orders` | `201` with `Location: /orders/{orderId}` and the consolidated order |
| `GET` | `/orders/{orderId}` | `200` with the order, or `404` problem |
| `POST` | `/orders/{orderId}/cancel` | `200` with the cancelled order, or `404`/`409` problem |

Malformed order identifiers return `404 application/problem+json`; the controller validates the identifier before querying, so Laravel does not return its default HTML 404.

Business and HTTP errors use `application/problem+json` with a stable `type`, `status`, `detail` and `errorCode`:

| HTTP | `errorCode` | When |
|---|---|---|
| 404 | `order_not_found` | The order does not exist |
| 409 | `invalid_order_transition` | The requested transition is not permitted |
| 409 | `order_cancellation_requires_reservation_release` | The order is `Confirmed` and reservation release does not exist |
| 422 | `order_validation_failed` | The request body is invalid |
| 422 | `order_quantity_exceeds_maximum` | A line or consolidated quantity exceeds `Quantity::MAX` |

## 8. AC-06 Coverage

AC-06 requires an explicit repeated-cancellation policy and no duplicated stock release.

Task007 fully defines and tests the explicit policy: a second cancellation of a `Cancelled` order returns `409 invalid_order_transition` and produces no second business effect.

Task007 does not own reservations, so it cannot exercise or guarantee stock-release deduplication. That half of AC-06 belongs to the future reservation-release task and remains pending.

## 9. Deliberate Exclusions and 2.0 Evolution

The MVP deliberately excludes:

- Order confirmation as an application use case or endpoint.
- Inventory reservation, reservation release and Orders/Inventory coordination.
- Payment authorisation, capture and refunds.
- Catalog, product names and product-existence validation.
- Prices, currency, discounts, taxes and commercial snapshots.
- Product variants, SKU-based line identity and stock locations.
- Order-line modification, order listing, search, reporting and deletion.
- Customer, shipping, fulfillment and warehouse management.
- Orders integration events, Outbox records and consumers.
- Authentication, authorisation and request idempotency keys.

These capabilities require explicit architectural decisions and must not be added by anticipation.

## 10. Open Decisions

- **OD-001** was `Open` during Task007; resolved for Task008 by ADR 006.
- **OD-006** was `Open` during Task007; resolved for Task008 by ADR 006.
- **OD-002** remains `Open`; Task007 does not publish integration events or introduce aggregate versions.
- **OD-005** remains `Deferred`; Orders uses opaque `ProductId` references.

## 11. Verification

- Orders suite: 180 tests, 817 assertions.
- Full suite: 866 tests, all passing.
- PHPStan: no errors, baseline unchanged.
- ECS: passes for every changed path.
- Concurrency: real MySQL, independent connections, observed row-lock contention, one effective transition.
