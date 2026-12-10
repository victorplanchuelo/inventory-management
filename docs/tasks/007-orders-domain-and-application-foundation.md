# Task 007 — Orders Domain and Application Foundation

**Status:** Verified

**Bounded Context:** Orders

**Phase:** Domain and Application Foundation

## 1. Objective

Implement the first functional version of the Orders bounded context.

The MVP must allow creating orders, retrieving an order by identifier and cancelling orders in the states supported by the current implementation.

Orders must own its aggregate, persistence, repositories, application use cases and HTTP adapters. Inventory remains the authority for physical stock and reservations. The Orders Inventory availability projection remains advisory and eventually consistent.

The task must leave the architecture ready for later payment, product-variant, pricing and Inventory-coordination work without implementing those capabilities prematurely.

This task does not implement order confirmation. Confirmation is a separate use case whose real Inventory reservation coordination is blocked by unresolved architectural decisions.

## 2. Architectural Principles

The implementation must follow these principles:

- Orders owns its aggregate, domain rules, persistence schema and repository adapter.
- Domain and Application must not depend on Laravel, Eloquent, HTTP or infrastructure adapters.
- The Domain must protect order state transitions and line invariants.
- Application services orchestrate use cases and transaction boundaries.
- Infrastructure implements persistence and HTTP inbound adapters.
- Orders must not read Inventory tables, Eloquent models, repositories or domain classes.
- Inventory remains the sole authority for stock, availability and reservations.
- The Orders Inventory availability projection is advisory and must never be used to authorise a reservation or a confirmation.
- No cross-context database transaction is introduced.
- No Payment, Catalog or product-descriptive model is introduced.
- No order price, currency, discount, tax or variant is introduced.
- No Order integration event or Outbox record is required in this MVP. Domain events remain internal.
- Registering a domain event in the aggregate does not dispatch or persist it. Task007 only records domain events in memory; publication requires a separate future design.
- The existing Shared contracts must be reused before creating alternatives.
- No generic CQRS framework, Event Sourcing, Redis, microservice or frontend is introduced.

## 3. Scope

### In scope

- `Order` Aggregate Root and order-line representation.
- `OrderId`, `ProductId`, `Quantity` and `OrderStatus` Value Objects.
- Order creation in the `Pending` state. Every order created through the MVP API remains `Pending`; `Confirmed` is only a domain state prepared for a future confirmation integration.
- Consolidation of duplicate `ProductId` lines by summing their quantities, with an explicit maximum and overflow detection.
- Explicit order state transitions and domain protection.
- Creation, retrieval and cancellation application use cases.
- Orders-owned MySQL persistence for orders and order lines.
- Repository contract and MySQL adapter.
- HTTP endpoints for the three MVP use cases.
- `application/problem+json` responses for business and HTTP errors.
- Unit, application, integration, concurrency and API tests.
- Documentation of the implemented lifecycle and the 2.0 evolution.

### Out of scope

- Order confirmation as an application use case or HTTP endpoint.
- Inventory stock reservation, reservation release or any Orders/Inventory coordination protocol.
- Payment, payment authorisation, capture or refunds.
- Catalog, product descriptions, product names or product existence validation.
- Prices, currency, discounts or taxes.
- Product variants, SKU-based line identity or stock-location identity.
- Order-line modification after creation.
- Order listing, search, pagination or reporting.
- Order deletion.
- Customer, shipping address, fulfillment, delivery or warehouse management.
- Orders integration events, Orders Outbox records or consumers.
- Authentication, authorisation or request idempotency keys.
- Event Sourcing, generic workflow engine, distributed transactions or a shared cross-context transaction.

## 4. Dependencies and Architectural Context

This task depends on:

- **Task 002 — Shared Domain Event Compatibility and Test Structure:** shared UUIDs, aggregate identifiers, domain-event compatibility and test organisation.
- **Task 003 — Transactional Outbox and Integration Infrastructure:** reusable `TransactionalSession` and Outbox infrastructure. Task007 does not record Orders Outbox messages.
- **Task 004 — Inbox, Idempotent Consumers and Event Ordering:** existing Inbox infrastructure used by Task005. Task007 does not add a consumer.
- **Task 005 — Orders Inventory Availability Projection:** existing Orders context, service provider, route file, Inbox configuration and advisory availability endpoint. Task007 must not change its behaviour.
- **Task 006 — Inventory Persistence and Stock Reservation:** existing Inventory persistence, reservation contracts and batch reservation limitations.

Relevant architecture documents:

- `docs/adr/001-modular-monolith.md`: bounded-context ownership and modular-monolith constraints.
- `docs/adr/002-atomic-stock-reservation.md`: Inventory owns its reservation transaction; cross-context confirmation coordination remains unresolved.
- `docs/adr/004-integration-events-and-cross-context-communication.md`: domain events and integration events are different contracts.
- `docs/adr/005-cross-context-projections.md`: projections are advisory and owned by the consuming context.
- `docs/architecture/architectural-reference.md`: layer responsibilities, primitive mapping and testing strategy.
- `docs/architecture/domain-model.md`: candidate Orders model and state rules.
- `docs/architecture/open-decisions.md`: OD-001, OD-002, OD-005 and OD-006.
- `docs/project/requirements.md`: FR-01, FR-03 and FR-04 plus the pending Orders lifecycle decisions.
- `docs/project/acceptance-criteria.md`: AC-03, AC-04, AC-06 (partially), AC-26, AC-28, AC-29 and AC-30 apply to this task.

### Dependency status

Task005 and Task006 are `Verified`.

Order confirmation, Confirmed-order reservation release and any automatic retry of Inventory reservations remain blocked by OD-001 and OD-006. They are not part of this task.

OD-002 remains open but does not block this task because Task007 does not consume or publish integration events and does not introduce aggregate versioning.

OD-005 remains deferred. Orders treats `ProductId` as an opaque external UUID and does not validate that a product exists.

## 5. Domain Model

### 5.1. Aggregate: Order

`Order` is the Aggregate Root.

It owns:

- Its `OrderId`.
- Its `OrderLines`.
- Its `OrderStatus`.
- Its state-transition rules.
- Its domain events.

The aggregate must expose behaviour, not mutable state. It must not expose a public status setter.

Proposed contract:

```php
namespace Manager\Orders\Domain;

final class Order extends AggregateRoot
{
    public static function create(OrderId $id, OrderLines $lines): self;
    public static function reconstitute(OrderId $id, OrderLines $lines, OrderStatus $status): self;

    public function id(): OrderId;
    public function lines(): OrderLines;
    public function status(): OrderStatus;

    public function confirm(): void;
    public function cancel(): void;
}
```

Rules:

- `create()` always produces a `Pending` order.
- No application or API path in Task007 creates an order in any status other than `Pending`. `Confirmed` remains unreachable through the API.
- `create()` rejects an empty line collection.
- `create()` records `OrderCreatedDomainEvent`.
- `confirm()` is allowed only from `Pending`.
- `cancel()` is allowed from `Pending` and `Confirmed`.
- `cancel()` is rejected from `Cancelled`.
- `cancel()` records `OrderCancelledDomainEvent`.
- `confirm()` records `OrderConfirmedDomainEvent`.
- `reconstitute()` validates the persisted state but records no domain events.
- Invalid transitions throw `InvalidOrderTransitionException`.
- The aggregate must not reference Inventory, Payment, Catalog or HTTP concepts.

### 5.2. Order lines and consolidation

The initial line representation contains `ProductId` and `Quantity`.

Proposed contract:

```php
namespace Manager\Orders\Domain;

final readonly class OrderLine
{
    public function __construct(ProductId $productId, Quantity $quantity);

    public function productId(): ProductId;
    public function quantity(): Quantity;

    public static function fromPrimitives(array $line): self;
    public function toPrimitives(): array;
}
```

`OrderLines` is an immutable collection of `OrderLine` objects. It uses composition instead of extending `Collection` so the inherited public constructor cannot bypass consolidation and empty-order invariants.

```php
namespace Manager\Orders\Domain;

final class OrderLines implements Countable, IteratorAggregate
{
    /** @param list<OrderLine> $lines */
    private function __construct(array $lines);

    public static function create(OrderLine ...$lines): self;

    public static function fromPrimitives(array $lines): self;

    /** @return list<OrderLine> */
    public function all(): array;

    /** @return list<array{productId: string, quantity: int}> */
    public function toPrimitives(): array;
}
```

The quantity maximum is explicit:

```php
namespace Manager\Orders\Domain\ValueObject;

final class Quantity extends IntValueObject
{
    public const int MAX = 1_000_000;
}
```

`Quantity::MAX` is the single source of truth for the MVP maximum. The value is a business-safe ceiling well below `PHP_INT_MAX`, so consolidation cannot overflow. The persistence `CHECK` constraint must use the same literal value.

Rules:

- Every line quantity must be strictly positive and must not exceed `Quantity::MAX`.
- `Quantity` rejects values above `Quantity::MAX`, fixed at `1_000_000` for this MVP.
- At least one line is required.
- Duplicate `ProductId` lines are consolidated by summing their quantities.
- Consolidation must detect overflow before it happens. When the accumulated quantity for a `ProductId` would exceed `Quantity::MAX`, the Domain throws `OrderQuantityExceedsMaximumException` and persists nothing.
- The first occurrence of a `ProductId` determines the line position in the response.
- Consolidation happens in the Domain, not in the controller or repository.
- The database also enforces one line per `(order_id, product_id)` as a second line of defence.
- Line identity is exclusively `ProductId` in this MVP.
- Lines are immutable after order creation. There is no add-line, update-line or remove-line behaviour.
- A future variant model must review both the line identity and the Inventory reservation contract. Inventory batch reservations currently reject duplicate product lines.

### 5.3. States and transitions

The only MVP states are:

- `Pending` (`pending`)
- `Confirmed` (`confirmed`)
- `Cancelled` (`cancelled`)

Permitted transitions:

| Current state | Target state | Permitted |
|---|---|---|
| `Pending` | `Confirmed` | Yes |
| `Pending` | `Cancelled` | Yes |
| `Confirmed` | `Cancelled` | Yes |
| `Cancelled` | Any state | No |
| `Confirmed` | `Pending` | No |
| `Confirmed` | `Confirmed` | No |
| `Pending` | `Pending` | No |
| `Cancelled` | `Cancelled` | No |

`OrderStatus` is a string-backed enum with a `canTransitionTo()` method. The aggregate is the only component allowed to change the status.

The `Confirmed -> Cancelled` transition is part of the domain model and must be unit-tested. The MVP application use case must reject it until a reliable reservation-release mechanism exists.

### 5.4. Domain events

The aggregate records three internal domain events:

- `OrderCreatedDomainEvent`: `orderId`, `lines`.
- `OrderConfirmedDomainEvent`: `orderId`.
- `OrderCancelledDomainEvent`: `orderId`.

Event names:

- `orders.order.created`
- `orders.order.confirmed`
- `orders.order.cancelled`

Rules:

- Events must implement `fromPrimitives()` and `toPrimitives()` symmetrically.
- Events must not contain prices, currency, credentials or customer data.
- Events must not expose Inventory state.
- These are domain events, not integration-event contracts.
- Recording a domain event only adds it to the aggregate's in-memory event list. Task007 does not dispatch, persist or publish it.
- The MVP does not publish them through the Outbox and does not define Orders integration events. Future integration-event publication requires its own design.

### 5.5. Domain exceptions

At minimum:

- `OrderNotFoundException` — `order_not_found`.
- `OrderMustHaveAtLeastOneLineException` — `order_must_have_at_least_one_line`.
- `OrderQuantityMustBePositiveException` — `order_quantity_must_be_positive`.
- `OrderQuantityExceedsMaximumException` — `order_quantity_exceeds_maximum`, including the offending quantity and the `Quantity::MAX` limit.
- `InvalidOrderTransitionException` — `invalid_order_transition`, including current and target state.
- `OrderAlreadyExistsException` — `order_already_exists`, for a duplicate identifier at persistence time.

Domain exceptions must extend the existing `Manager\Shared\Domain\DomainError` and expose a stable error code. They must not expose persistence or HTTP details.

## 6. Application Use Cases

### 6.1. Create order

```php
namespace Manager\Orders\Application\Order\Create;

final readonly class OrderCreator
{
    public function __construct(
        private OrderRepository $repository,
        private TransactionalSession $session,
        private UuidGenerator $uuidGenerator
    ) {}

    /**
     * @param list<array{productId: string, quantity: int}> $lines
     */
    public function create(array $lines): OrderResponse;
}
```

Behaviour:

1. Generate an `OrderId` with the existing `UuidGenerator`.
2. Build `OrderLines` from primitives. The Domain validates positivity, the `Quantity::MAX` limit, consolidation overflow, and consolidates duplicate lines.
3. Create the `Order` in `Pending`. No input can request another status.
4. Persist the new aggregate with `OrderRepository::add()` inside one `TransactionalSession` transaction using the default single attempt.
5. Return an `OrderResponse` with the generated identifier, `pending` status and consolidated lines.

The application service generates the identifier. The controller must not generate it and must not access the repository.

### 6.2. Retrieve order

```php
namespace Manager\Orders\Application\Order\Get;

final readonly class GetOrderQuery implements Query
{
    public function __construct(public string $orderId) {}

    public function orderId(): string;
}

final readonly class GetOrderQueryHandler implements QueryHandler
{
    public function __construct(private OrderRepository $repository) {}

    public function __invoke(GetOrderQuery $query): ?OrderResponse;
}
```

The handler returns `null` when the order does not exist. The API layer maps `null` to a documented 404 problem response.

### 6.3. Cancel order

```php
namespace Manager\Orders\Application\Order\Cancel;

final readonly class OrderCanceller
{
    public function __construct(
        private OrderRepository $repository,
        private TransactionalSession $session
    ) {}

    public function cancel(string $orderId): OrderResponse;
}
```

Behaviour:

1. Open an Orders transaction through `TransactionalSession::execute()` with the default `attempts = 1`.
2. Load the order with a row lock.
3. Return `OrderNotFoundException` when it does not exist.
4. Reject `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException`.
5. Delegate `Pending -> Cancelled` to the aggregate.
6. Persist the status change with `OrderRepository::save()`.
7. Return the updated `OrderResponse`.

Task007 intentionally does not retry transactions automatically. `TransactionalSession::execute()` is invoked with its default single attempt. A retry policy would have to guarantee that the closure reloads the aggregate and that no business effect is repeated; that policy is not assumed or invented here. If a later task introduces retries, it must document the retryable failures and the reload semantics per use case.

A second cancellation of a `Cancelled` order must fail with `InvalidOrderTransitionException`. It must not repeat any business effect. This is the explicit MVP policy required by AC-06. Because Task007 owns no reservations, it cannot exercise stock-release deduplication; that guarantee remains part of a future reservation-release task.

The application exception is explicit and stable:

```php
namespace Manager\Orders\Application\Order\Cancel\Exception;

final class OrderCancellationRequiresReservationReleaseException extends RuntimeException
{
    public function __construct(private readonly OrderId $orderId);

    public function orderId(): OrderId;
    public function errorCode(): string; // order_cancellation_requires_reservation_release
}
```

This is an application policy, not a domain rule. The domain still permits `Confirmed -> Cancelled`.

### 6.4. Confirmation

No `ConfirmOrder` application service and no confirmation endpoint are implemented in this task.

All orders created through the Task007 API remain `Pending`. `Confirmed` is a domain state prepared for a future confirmation integration; no Task007 endpoint or application service can reach it. If a `Confirmed` order is loaded from persistence, the Application rejects its cancellation until reservation release exists.

The domain `confirm()` method exists and is unit-tested so the lifecycle is complete and protected. It does not reserve stock.

A real confirmation use case requires:

- A decided Orders/Inventory coordination protocol (OD-001).
- Idempotent reservation requests (OD-006).
- Atomic multi-product reservation through the Inventory application boundary.
- Defined compensation and recovery for failures between Inventory and Orders.
- A decision about the intermediate order state during coordination.

These decisions remain open. Task007 must not simulate them, invent a protocol or create a fake Payment/Inventory adapter.

### 6.5. Command bus decision

`Manager\Shared\Domain\Bus\Command\CommandBus::dispatch()` returns `void`.

The create use case must return the generated identifier. The cancel use case returns the updated representation. Therefore Orders write use cases are application services (`OrderCreator`, `OrderCanceller`) invoked by the API adapter.

The Shared `CommandBus` contract is not modified. This avoids a transversal change across bounded contexts and keeps commands from becoming query mechanisms.

## 7. Persistence Model

Orders owns two tables. All identifiers use `CHAR(36)`. All date-time columns use `DATETIME` and store UTC wall-clock values. The final SQL types and constraint syntax must follow the existing MySQL 8.0 conventions.

### 7.1. `orders`

| Column | Type | Constraints |
|---|---|---|
| `id` | `CHAR(36)` | Primary key |
| `status` | `VARCHAR(16)` | Not null |
| `created_at` | `DATETIME` | Not null, UTC |
| `updated_at` | `DATETIME` | Not null, UTC |

Additional constraint:

```sql
CHECK (status IN ('pending', 'confirmed', 'cancelled'))
```

Rules:

- No price, currency, discount, tax, variant or customer column.
- No `aggregate_version` column.
- No `deleted_at` soft-delete column.
- Status changes are persisted by the repository, never by direct SQL from Application or API code.

### 7.2. `orders_order_lines`

| Column | Type | Constraints |
|---|---|---|
| `id` | `BIGINT UNSIGNED` | Primary key, auto-increment, persistence only |
| `order_id` | `CHAR(36)` | Not null, foreign key to `orders.id` |
| `product_id` | `CHAR(36)` | Not null |
| `quantity` | `BIGINT UNSIGNED` | Not null |
| `position` | `INT UNSIGNED` | Not null, 0-based line order |
| `created_at` | `DATETIME` | Not null, UTC |
| `updated_at` | `DATETIME` | Not null, UTC |

Constraints and indexes:

- Primary key `id`.
- Unique key `orders_order_lines_order_id_product_id_unique` on `(order_id, product_id)`.
- Unique key `orders_order_lines_order_id_position_unique` on `(order_id, position)`.
- Foreign key `orders_order_lines_order_id_foreign` with `CASCADE ON DELETE`.
- `CHECK (quantity >= 1 AND quantity <= 1000000)`.

The literal `1000000` must match `Manager\Orders\Domain\ValueObject\Quantity::MAX`. A database write above that limit must fail even if Domain validation is bypassed.

Rules:

- The technical `id` exists only to let Eloquent identify a line row. It is not exposed in the Domain or API and does not introduce an `OrderLineId`.
- The unique `(order_id, product_id)` key enforces one line per product inside an order.
- The unique `(order_id, position)` key enforces one position per order.
- Positions are 0-based, contiguous and follow the first-occurrence order fixed by the Domain.
- Lines are read ordered by `position`, so creation and retrieval return the same order.
- There is no domain-level line identifier in the MVP.
- Lines belong exclusively to their order.
- Line rows are inserted with the order and are not modified afterwards.
- No product-descriptive snapshot is stored.

### 7.3. Repository

```php
namespace Manager\Orders\Domain;

interface OrderRepository
{
    public function search(OrderId $id): ?Order;

    public function searchForUpdate(OrderId $id): ?Order;

    public function add(Order $order): void;

    public function save(Order $order): void;
}
```

Rules:

- `search()` returns the complete aggregate with its lines.
- `searchForUpdate()` requires an active transaction and locks the order row. It throws `LogicException` before issuing any query when no transaction is active.
- `add()` inserts a new aggregate and all its lines. It must not update an existing order.
- A duplicate order identifier in `add()` maps to `OrderAlreadyExistsException`.
- `save()` updates an existing aggregate's status and `updated_at`. It does not insert, and it does not update lines in the MVP.
- `save()` on a missing order maps to `OrderNotFoundException`.
- Application code chooses `add()` for creation and `save()` for cancellation. There is no insert-or-update ambiguity.
- The adapter must not expose Eloquent models, query builders or SQL to Application or Domain.
- The adapter must use the same default connection as `TransactionalSession`.
- The repository must not access Inventory tables or models.

### 7.4. Transaction boundaries

- Creation inserts the order and every line in one Orders transaction. A failure in any insert rolls back the whole creation.
- Cancellation locks and updates one order in one Orders transaction.
- Retrieval uses no transaction.
- No transaction spans Orders and Inventory.
- No Orders Outbox record is written because this task does not publish integration events.

## 8. API

### 8.1. `POST /orders`

Request:

```json
{
  "lines": [
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 2 },
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 3 }
  ]
}
```

Validation:

- `lines` is required, an array and contains at least one element.
- `lines.*.productId` is required and a valid UUID.
- `lines.*.quantity` is required, an integer, at least `1`, and at most `1000000` (`Quantity::MAX`).
- Duplicate `productId` values are allowed and consolidated.
- `status` and `id` are prohibited in the request.

Success:

```http
HTTP/1.1 201 Created
Content-Type: application/json
Location: /orders/{orderId}
```

```json
{
  "id": "9e3a0f6b-6f6a-4f6f-9f6a-2f6f6a4f6f6a",
  "status": "pending",
  "lines": [
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 5 }
  ]
}
```

The response contains only the fields needed by the MVP use cases. Lines are returned in the persisted position order.

### 8.2. `GET /orders/{orderId}`

Success:

```http
HTTP/1.1 200 OK
Content-Type: application/json
```

```json
{
  "id": "9e3a0f6b-6f6a-4f6f-9f6a-2f6f6a4f6f6a",
  "status": "pending",
  "lines": [
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 5 }
  ]
}
```

A missing order returns the documented 404 problem response. A malformed identifier also returns `404 application/problem+json`, not an HTML response from the routing layer; the controller validates the identifier before querying.

### 8.3. `POST /orders/{orderId}/cancel`

Success:

```http
HTTP/1.1 200 OK
Content-Type: application/json
```

```json
{
  "id": "9e3a0f6b-6f6a-4f6f-9f6a-2f6f6a4f6f6a",
  "status": "cancelled",
  "lines": [
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 5 }
  ]
}
```

A missing order returns 404. A malformed identifier returns `404 application/problem+json`, not an HTML routing response. A `Cancelled` order returns 409 with `invalid_order_transition`. A `Confirmed` order returns 409 with `order_cancellation_requires_reservation_release`.

### 8.4. Error contract

All business and HTTP errors use `application/problem+json`.

Common structure:

```json
{
  "type": "https://stockflow.example/problems/{problem}",
  "title": "Human-readable title",
  "status": 409,
  "detail": "Stable explanation of the failure.",
  "errorCode": "stable_error_code"
}
```

Documented problems:

| HTTP | `type` suffix | `errorCode` | When |
|---|---|---|---|
| 404 | `order-not-found` | `order_not_found` | The order does not exist. |
| 409 | `invalid-order-transition` | `invalid_order_transition` | The requested transition is not permitted, including cancelling an already-cancelled order. |
| 409 | `order-cancellation-requires-reservation-release` | `order_cancellation_requires_reservation_release` | The order is `Confirmed` and reservation release is not implemented. |
| 422 | `order-validation-failed` | `order_validation_failed` | The request body is invalid. |
| 422 | `order-quantity-exceeds-maximum` | `order_quantity_exceeds_maximum` | A line quantity or a consolidated quantity exceeds `Quantity::MAX`. |

Order-specific errors include `orderId` when an order identifier is available. Validation errors include an `errors` object with field-level messages.

No controller may improvise a different error envelope. A single API response helper owns the problem structures.

## 9. Proposed Structure and Files

Subject to validation during implementation:

```text
src/Orders/
├── Domain/
│   ├── Order.php
│   ├── OrderLine.php
│   ├── OrderLines.php
│   ├── OrderRepository.php
│   ├── Event/
│   │   ├── OrderCreatedDomainEvent.php
│   │   ├── OrderConfirmedDomainEvent.php
│   │   └── OrderCancelledDomainEvent.php
│   ├── Exception/
│   │   ├── InvalidOrderTransitionException.php
│   │   ├── OrderAlreadyExistsException.php
│   │   ├── OrderMustHaveAtLeastOneLineException.php
│   │   ├── OrderNotFoundException.php
│   │   ├── OrderQuantityExceedsMaximumException.php
│   │   └── OrderQuantityMustBePositiveException.php
│   └── ValueObject/
│       ├── OrderId.php
│       ├── OrderStatus.php
│       ├── ProductId.php
│       └── Quantity.php
├── Application/
│   └── Order/
│       ├── OrderResponse.php
│       ├── Cancel/
│       │   ├── Exception/OrderCancellationRequiresReservationReleaseException.php
│       │   └── OrderCanceller.php
│       ├── Create/
│       │   └── OrderCreator.php
│       └── Get/
│           ├── GetOrderQuery.php
│           └── GetOrderQueryHandler.php
└── Infrastructure/
    ├── Api/
    │   ├── Controllers/
    │   │   ├── CancelOrderController.php
    │   │   ├── CreateOrderController.php
    │   │   └── GetOrderController.php
    │   ├── Requests/
    │   │   └── CreateOrderRequest.php
    │   └── Responses/
    │       └── OrderProblemResponse.php
    └── Persistence/
        ├── Eloquent/Models/
        │   ├── OrderEloquentModel.php
        │   └── OrderLineEloquentModel.php
        ├── Mappers/
        │   └── OrderPersistenceMapper.php
        └── Repositories/
            └── MySqlOrderRepository.php
```

Migrations:

- `database/migrations/2026_12_01_000001_create_orders_table.php`
- `database/migrations/2026_12_01_000002_create_orders_order_lines_table.php`

Existing files to modify:

- `app/Providers/OrdersServiceProvider.php`: repository, application services and query-handler bindings.
- `routes/orders.php`: create, retrieve and cancel routes. The existing inventory-availability route must remain first.
- `bootstrap/app.php`: no change expected; the Orders route prefix already exists.
- `config/inbox.php`: no change expected; the Orders context is already configured by Task005.
- `config/outbox.php`: no change; no Orders Outbox publication is introduced.

Existing components to reuse:

- `Manager\Shared\Domain\Aggregate\AggregateRoot`.
- `Manager\Shared\Domain\Bus\Event\DomainEvent`.
- `Manager\Shared\Domain\ValueObject\Uuid`.
- `Manager\Shared\Domain\UuidGenerator`.
- `Manager\Shared\Application\Transaction\TransactionalSession`.
- `Manager\Shared\ApiBaseController`.
- `Manager\Shared\Domain\Bus\Query\QueryBus`.

## 10. Testing Strategy

### 10.1. Domain unit tests

No Laravel, database or external infrastructure.

Test:

- Order creation starts in `Pending`.
- Empty order is rejected.
- Zero and negative line quantities are rejected.
- Quantities above `Quantity::MAX` are rejected.
- Duplicate `ProductId` lines are consolidated by summing quantities.
- Consolidation that would exceed `Quantity::MAX` throws `OrderQuantityExceedsMaximumException` and does not silently overflow.
- First-occurrence order is preserved.
- Every permitted transition succeeds.
- Every forbidden transition fails and leaves the state unchanged.
- `Cancelled` is terminal.
- `Confirmed -> Cancelled` is permitted by the aggregate.
- `Confirmed -> Pending` and `Confirmed -> Confirmed` are rejected.
- Domain events are recorded with the expected payloads.
- Domain events round-trip through `fromPrimitives()` and `toPrimitives()`.
- Reconstitution preserves state and records no events.

### 10.2. Application unit tests

Use test doubles for repositories, transactions and UUID generation.

Test:

- `OrderCreator` generates the identifier, creates a `Pending` order and calls `add()` inside a transaction.
- `OrderCreator` returns a response with the consolidated lines.
- `OrderCreator` does not persist when the Domain rejects the input.
- `GetOrderQueryHandler` returns a response for an existing order and `null` otherwise.
- `OrderCanceller` cancels a `Pending` order and persists it with `save()`.
- `OrderCanceller` rejects a `Confirmed` order with `OrderCancellationRequiresReservationReleaseException` and does not save.
- `OrderCanceller` rejects a `Cancelled` order with `InvalidOrderTransitionException` and does not save.
- `OrderCanceller` returns `OrderNotFoundException` for an unknown order.
- Transaction failures propagate with the default single attempt; the MVP does not retry automatically or repeat a cancellation effect.

### 10.3. Infrastructure integration tests

Use the real MySQL test database.

Test:

- Migrations create `orders` and `orders_order_lines`.
- The status check rejects unsupported values.
- The quantity check rejects zero, negative quantities and quantities above `1000000`.
- The unique product key rejects duplicate product lines.
- The unique key rejects duplicate line positions.
- The foreign key preserves referential integrity.
- Repository round-trip preserves identifiers, status and lines.
- Persisted positions are contiguous with no repetitions and retrieval keeps the original line order.
- Duplicate product lines are consolidated into one persisted line per product.
- `add()` inserts a new aggregate and rejects a duplicate order identifier.
- `save()` updates an existing status without inserting a new order or modifying lines.
- `save()` on a missing order fails with `OrderNotFoundException`.
- Creation rolls back the order when a line cannot be persisted.
- Status updates persist without modifying lines.
- UTC timestamps are stored and read correctly.
- `searchForUpdate()` requires an active transaction.
- Two concurrent cancellation attempts on the same order: only one succeeds and the other observes `Cancelled`; no second business effect is produced.

### 10.4. API feature tests

Test:

- `POST /orders` returns 201, `Location` and the consolidated representation.
- Duplicate product lines are consolidated in the response.
- Empty `lines`, missing fields, invalid UUIDs, non-positive quantities and quantities above `1000000` return 422 `application/problem+json`.
- Duplicate lines whose consolidated sum exceeds `1000000` return 422 `order_quantity_exceeds_maximum`.
- `GET /orders/{orderId}` returns 200 with the persisted order.
- `GET /orders/{orderId}` returns 404 problem for an unknown order.
- `GET /orders/not-a-uuid` returns `404 application/problem+json` with a problem body, not HTML.
- `POST /orders/not-a-uuid/cancel` returns `404 application/problem+json` with a problem body, not HTML.
- `POST /orders/{orderId}/cancel` cancels a `Pending` order and returns 200.
- Repeated cancellation returns 409 `invalid_order_transition` and does not change the order again.
- Cancelling a `Confirmed` order returns 409 `order_cancellation_requires_reservation_release`.
- Cancelling an unknown order returns 404.
- Every error response has `Content-Type: application/problem+json`.
- Orders endpoints do not query Inventory tables, repositories or models.

## 11. Acceptance Criteria

- [x] `Order` is an Aggregate Root that protects its status and line invariants.
- [x] Orders are created in `Pending`, and no Task007 API path can create another status.
- [x] Order creation does not depend on the Inventory availability projection.
- [x] An order without lines is rejected by the Domain and by the API.
- [x] Zero and negative line quantities are rejected.
- [x] Quantities above `Quantity::MAX` (`1000000`) are rejected by the Domain, the API and the persistence constraint.
- [x] Duplicate `ProductId` lines are consolidated by summing quantities.
- [x] Consolidation overflow throws `OrderQuantityExceedsMaximumException` without wrapping or silently truncating.
- [x] Consolidation overflow returns the documented 422 `order_quantity_exceeds_maximum` problem.
- [x] The first occurrence determines the consolidated line position.
- [x] `Pending -> Confirmed`, `Pending -> Cancelled` and `Confirmed -> Cancelled` are permitted by the Domain.
- [x] `Cancelled -> *`, `Confirmed -> Pending` and `Confirmed -> Confirmed` are rejected.
- [x] No Application or Infrastructure code sets the status directly.
- [x] `Cancelled` is terminal.
- [x] The domain records `OrderCreated`, `OrderConfirmed` and `OrderCancelled` domain events. Registering them neither dispatches nor persists them.
- [x] Domain events are not published as integration events and no Orders Outbox record is introduced.
- [x] `OrderRepository` has explicit `add()` for inserts and `save()` for updates; creation uses `add()` and cancellation uses `save()`.
- [x] Orders owns `orders` and `orders_order_lines`, their migrations and repository adapter.
- [x] `orders_order_lines` has a technical primary key, referential integrity, one line per `(order_id, product_id)` and one position per order.
- [x] Persisted line positions preserve the first-occurrence order across creation and retrieval.
- [x] No price, currency, discount, tax, variant, customer or product-description column exists.
- [x] `POST /orders` returns 201 with the generated identifier, `pending` status and consolidated lines.
- [x] `GET /orders/{orderId}` returns 200 or the documented 404 problem.
- [x] Malformed order identifiers return `404 application/problem+json`, never an HTML routing response.
- [x] `POST /orders/{orderId}/cancel` cancels `Pending` orders and returns 200.
- [x] Cancelling a `Confirmed` order is rejected by the Application with an explicit business error.
- [x] Repeated cancellation returns 409 and does not duplicate any business effect.
- [x] Concurrent cancellation is row-locked and produces one effective transition.
- [x] `OrderCreator` and `OrderCanceller` use `TransactionalSession` with a single attempt and do not reuse Inventory retry mechanisms.
- [x] Business and HTTP errors use the documented `application/problem+json` structures.
- [x] The API does not query Inventory tables, Eloquent models, repositories or domain classes.
- [x] No confirmation use case, reservation, Payment module or Orders/Inventory coordination is implemented.
- [x] Unit, application, integration, concurrency and API tests cover the required behaviour and failure cases.
- [x] ECS passes for every changed path.
- [x] PHPStan level 5 passes without new baseline entries.
- [x] The full test suite passes.

### Global acceptance criteria coverage

Covered by Task007:

- AC-03 — Empty order.
- AC-04 — Invalid quantity.
- AC-26 — Product references use `ProductId` without a Catalog aggregate.
- AC-28 — Independent domain tests.
- AC-29 — Documented HTTP contract and validation.
- AC-30 — Automated quality checks.

Partially covered by Task007:

- AC-06 — Repeated cancellation. The criterion asks for an explicit domain policy and no duplicated stock release. Task007 defines and tests the explicit policy (a second cancellation returns 409 `invalid_order_transition` and produces no second business effect), but it owns no reservations, so it cannot demonstrate or guarantee stock-release deduplication. That half of AC-06 belongs to the future reservation-release task.

Not covered by Task007; they belong to a later confirmation/reservation task:

- AC-01 — Order confirmed with sufficient stock.
- AC-02 — Insufficient stock for one line.
- AC-05 — Cancellation with active reservations and release.
- AC-07 — Two orders competing for the last units.
- AC-08 — Deterministic lock ordering across Inventory products.
- AC-09 — Cross-context rollback.
- AC-10 and AC-11 — Orders Outbox and confirmed-order publication.
- AC-24 — Authoritative stock validation during confirmation.

## 12. Risks and Open Decisions

### OD-001 — Atomicity of order confirmation across bounded contexts

Status: Open.

Task007 does not implement confirmation or reservation coordination. It documents the dependency and leaves OD-001 unresolved.

### OD-006 — Reservation request idempotency

Status: Open.

Task007 does not call Inventory reservations. It does not define an idempotency key or retry protocol.

### OD-002 — Aggregate versioning and event ordering

Status: Open.

Task007 does not consume or publish integration events and does not introduce aggregate versions. Existing Task005 ordering behaviour is unchanged.

### OD-005 — Initial Catalog scope

Status: Deferred.

Orders treats `ProductId` as an opaque UUID. It does not validate product existence and does not store product descriptions.

### Other risks

- No order-creation idempotency: a client retry can create a second order. This is outside the MVP.
- No authentication or authorisation.
- No order listing or search.
- No line modification; corrections require cancel-and-recreate.
- `Confirmed` orders cannot be created through the API. If a confirmed order is later loaded from persistence, cancellation is blocked by the Application until reservation release exists.
- The technical primary key, unique line keys and Eloquent `hasMany` relation must be validated before implementation. If Eloquent cannot represent the relation cleanly, the adapter must use the query builder without changing the Domain contract.
- Domain events are registered in memory but are not dispatched, persisted or published. A future task must define Orders integration events, Outbox recording and consumers.
- Transaction retries are intentionally omitted (`attempts = 1`). Deadlock or transient-failure retry policy is not part of the MVP and must not be assumed from another context.
- `Quantity::MAX` is an MVP policy limit. Changing it requires updating the Domain constant, the SQL `CHECK` literal, API validation and tests together.
- Concurrent cancellation tests require real MySQL connections and the existing concurrency-test conventions.

## 13. Out of Scope and Future Work (2.0)

The following capabilities are explicitly deferred and must not be implemented in Task007:

- Product variants and SKU-based line identity.
- Historical commercial snapshots: product name, variant, unit price, currency, discounts and taxes.
- A `Money` Value Object with integer minor units and ISO 4217 currency codes. Floating-point monetary values must not be used.
- Payment integration and payment authorisation, capture and refunds.
- Controlled order modification and reservation adjustments.
- Order confirmation with authoritative Inventory reservation.
- Reservation release on cancellation of confirmed orders.
- Fulfillment, preparation, shipping and delivery states.
- Cancellation rules conditioned by the fulfillment lifecycle.
- Robust Orders/Inventory coordination, compensation and idempotency.
- Advanced handling of Inventory availability changes.
- Orders integration events and Outbox publication.
- Order listing, search and reporting.
- Customer, shipping address and warehouse management.
- Authentication and authorisation.

These capabilities require explicit architectural decisions and must not be added to the MVP by anticipation.

## 14. Delivery Record

**Implementation status:** Verified. Phases 1 to 4 are complete and the technical review was approved on 2026-12-10.

**Delivered phases:**

1. Create order end-to-end — commit `1b644dc`.
2. Retrieve order by identifier — commit `a905639`.
3. Cancel order, guard confirmed orders and prove concurrency — commit `855f667`.
4. Documentation and delivery closure — commit `70277ad`.

**Implementation plan:** `.agents/plans/2026_12_02-orders-domain-and-application-foundation/2026_12_02-orders-domain-and-application-foundation-plan.md`.

**Verification evidence (2026-12-10):**

- Orders suite: 180 tests, 817 assertions.
- Full suite: 866 tests, all passing.
- PHPStan `--no-progress --memory-limit=1G`: no errors and no new baseline entries.
- ECS: no errors in every changed path.
- Cancellation concurrency: real MySQL, independent connections, a third connection holds the order row, `performance_schema` confirms both workers waiting, then one cancellation succeeds and the other observes `InvalidOrderTransitionException`. The test fails if `lockForUpdate()` is removed.
- `save()` no-op: an existing order with an unchanged status is persisted without being reported as `OrderNotFoundException`.

**AC-06 coverage:** Partially covered. The explicit repeated-cancellation policy is implemented and tested (second cancellation returns `409 invalid_order_transition` with no second business effect). Stock-release deduplication belongs to the future reservation-release task.

**Open items:**

- OD-001 remains `Open` and blocks order confirmation.
- OD-006 remains `Open` and blocks automatic reservation retries and confirmation.
- OD-002 remains `Open`; Task007 does not publish integration events or introduce aggregate versions.
- OD-005 remains `Deferred`; Orders uses opaque `ProductId` references.
- Order confirmation, Inventory reservation and reservation release are not implemented.
- No Orders integration event, Outbox record or consumer is introduced.

**Review status:** Task007 was verified and the technical review was approved on 2026-12-10. The review confirmed the real row-lock contention evidence, the `save()` no-op semantics and the documentation traceability. No pull request has been created.
