# Task 007 — Orders Domain and Application Foundation

**Status:** Proposed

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
- The existing Shared contracts must be reused before creating alternatives.
- No generic CQRS framework, Event Sourcing, Redis, microservice or frontend is introduced.

## 3. Scope

### In scope

- `Order` Aggregate Root and order-line representation.
- `OrderId`, `ProductId`, `Quantity` and `OrderStatus` Value Objects.
- Order creation in the `Pending` state.
- Consolidation of duplicate `ProductId` lines by summing their quantities.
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
- `docs/project/acceptance-criteria.md`: AC-03, AC-04, AC-06, AC-26, AC-28, AC-29 and AC-30 apply to this task.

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

`OrderLines` is a collection of `OrderLine` objects.

```php
namespace Manager\Orders\Domain;

final class OrderLines extends Collection
{
    /** @param list<OrderLine> $lines */
    public static function create(array $lines): self;

    public static function fromPrimitives(array $lines): self;

    /** @return list<OrderLine> */
    public function all(): array;

    /** @return list<array{productId: string, quantity: int}> */
    public function toPrimitives(): array;
}
```

Rules:

- Every line quantity must be strictly positive.
- At least one line is required.
- Duplicate `ProductId` lines are consolidated by summing their quantities.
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
- The MVP does not publish them through the Outbox and does not define Orders integration events.

### 5.5. Domain exceptions

At minimum:

- `OrderNotFoundException` — `order_not_found`.
- `OrderMustHaveAtLeastOneLineException` — `order_must_have_at_least_one_line`.
- `OrderQuantityMustBePositiveException` — `order_quantity_must_be_positive`.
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
2. Build `OrderLines` from primitives. The Domain validates and consolidates.
3. Create the `Order` in `Pending`.
4. Persist the order and all its lines inside one `TransactionalSession` transaction.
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

1. Open an Orders transaction with the existing bounded retry policy.
2. Load the order with a row lock.
3. Return `OrderNotFoundException` when it does not exist.
4. Reject `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException`.
5. Delegate `Pending -> Cancelled` to the aggregate.
6. Persist the status change.
7. Return the updated `OrderResponse`.

A second cancellation of a `Cancelled` order must fail with `InvalidOrderTransitionException`. It must not repeat any business effect.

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
| `order_id` | `CHAR(36)` | Not null, foreign key to `orders.id` |
| `product_id` | `CHAR(36)` | Not null |
| `quantity` | `BIGINT UNSIGNED` | Not null |
| `created_at` | `DATETIME` | Not null, UTC |
| `updated_at` | `DATETIME` | Not null, UTC |

Constraints and indexes:

- Primary key `(order_id, product_id)`.
- Foreign key `orders_order_lines_order_id_foreign` with `CASCADE ON DELETE`.
- `CHECK (quantity > 0)`.

Rules:

- The composite primary key enforces one line per product inside an order.
- There is no separate line identifier in the MVP.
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

    public function save(Order $order): void;
}
```

Rules:

- `search()` returns the complete aggregate with its lines.
- `searchForUpdate()` requires an active transaction and locks the order row. It throws `LogicException` before issuing any query when no transaction is active.
- `save()` inserts the order and all lines for a new aggregate.
- For an existing aggregate, `save()` updates the status and `updated_at`. It does not update lines in the MVP.
- Duplicate order identifiers map to `OrderAlreadyExistsException`.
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
- `lines.*.quantity` is required, an integer and at least `1`.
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

The response contains only the fields needed by the MVP use cases.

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

A missing order returns the documented 404 problem response. A malformed identifier that does not satisfy the route UUID constraint also returns 404.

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

A missing order returns 404. A `Cancelled` order returns 409 with `invalid_order_transition`. A `Confirmed` order returns 409 with `order_cancellation_requires_reservation_release`.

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
- `Manager\Shared\Infrastructure\Outbox\OutboxConnectionFactory`.
- `Manager\Shared\ApiBaseController`.
- `Manager\Shared\Domain\Bus\Query\QueryBus`.

## 10. Testing Strategy

### 10.1. Domain unit tests

No Laravel, database or external infrastructure.

Test:

- Order creation starts in `Pending`.
- Empty order is rejected.
- Zero and negative line quantities are rejected.
- Duplicate `ProductId` lines are consolidated by summing quantities.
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

- `OrderCreator` generates the identifier, creates a `Pending` order and persists it inside a transaction.
- `OrderCreator` returns a response with the consolidated lines.
- `OrderCreator` does not persist when the Domain rejects the input.
- `GetOrderQueryHandler` returns a response for an existing order and `null` otherwise.
- `OrderCanceller` cancels a `Pending` order.
- `OrderCanceller` rejects a `Confirmed` order with `OrderCancellationRequiresReservationReleaseException` and does not save.
- `OrderCanceller` rejects a `Cancelled` order with `InvalidOrderTransitionException` and does not save.
- `OrderCanceller` returns `OrderNotFoundException` for an unknown order.
- The cancellation transaction is retried through the configured policy.

### 10.3. Infrastructure integration tests

Use the real MySQL test database.

Test:

- Migrations create `orders` and `orders_order_lines`.
- The status check rejects unsupported values.
- The quantity check rejects zero and negative quantities.
- The composite key rejects duplicate product lines.
- The foreign key preserves referential integrity.
- Repository round-trip preserves identifiers, status and lines.
- Creation rolls back the order when a line cannot be persisted.
- Status updates persist without modifying lines.
- UTC timestamps are stored and read correctly.
- `searchForUpdate()` requires an active transaction.
- Two concurrent cancellation attempts on the same order: only one succeeds and the other observes `Cancelled`; no second business effect is produced.

### 10.4. API feature tests

Test:

- `POST /orders` returns 201, `Location` and the consolidated representation.
- Duplicate product lines are consolidated in the response.
- Empty `lines`, missing fields, invalid UUIDs and non-positive quantities return 422 `application/problem+json`.
- `GET /orders/{orderId}` returns 200 with the persisted order.
- `GET /orders/{orderId}` returns 404 problem for an unknown order.
- `GET /orders/not-a-uuid` returns 404.
- `POST /orders/{orderId}/cancel` cancels a `Pending` order and returns 200.
- Repeated cancellation returns 409 `invalid_order_transition` and does not change the order again.
- Cancelling a `Confirmed` order returns 409 `order_cancellation_requires_reservation_release`.
- Cancelling an unknown order returns 404.
- Every error response has `Content-Type: application/problem+json`.
- Orders endpoints do not query Inventory tables, repositories or models.

## 11. Acceptance Criteria

- [ ] `Order` is an Aggregate Root that protects its status and line invariants.
- [ ] Orders are created in `Pending`.
- [ ] Order creation does not depend on the Inventory availability projection.
- [ ] An order without lines is rejected by the Domain and by the API.
- [ ] Zero and negative line quantities are rejected.
- [ ] Duplicate `ProductId` lines are consolidated by summing quantities.
- [ ] The first occurrence determines the consolidated line position.
- [ ] `Pending -> Confirmed`, `Pending -> Cancelled` and `Confirmed -> Cancelled` are permitted by the Domain.
- [ ] `Cancelled -> *`, `Confirmed -> Pending` and `Confirmed -> Confirmed` are rejected.
- [ ] No Application or Infrastructure code sets the status directly.
- [ ] `Cancelled` is terminal.
- [ ] The domain records `OrderCreated`, `OrderConfirmed` and `OrderCancelled` domain events.
- [ ] Domain events are not published as integration events and no Orders Outbox record is introduced.
- [ ] Orders owns `orders` and `orders_order_lines`, their migrations and repository adapter.
- [ ] `orders_order_lines` has referential integrity and one line per `(order_id, product_id)`.
- [ ] No price, currency, discount, tax, variant, customer or product-description column exists.
- [ ] `POST /orders` returns 201 with the generated identifier, `pending` status and consolidated lines.
- [ ] `GET /orders/{orderId}` returns 200 or the documented 404 problem.
- [ ] `POST /orders/{orderId}/cancel` cancels `Pending` orders and returns 200.
- [ ] Cancelling a `Confirmed` order is rejected by the Application with an explicit business error.
- [ ] Repeated cancellation returns 409 and does not duplicate any business effect.
- [ ] Concurrent cancellation is row-locked and produces one effective transition.
- [ ] Business and HTTP errors use the documented `application/problem+json` structures.
- [ ] The API does not query Inventory tables, Eloquent models, repositories or domain classes.
- [ ] No confirmation use case, reservation, Payment module or Orders/Inventory coordination is implemented.
- [ ] Unit, application, integration, concurrency and API tests cover the required behaviour and failure cases.
- [ ] ECS passes for every changed path.
- [ ] PHPStan level 5 passes without new baseline entries.
- [ ] The full test suite passes.

### Global acceptance criteria coverage

Covered by Task007:

- AC-03 — Empty order.
- AC-04 — Invalid quantity.
- AC-06 — Repeated cancellation policy: the MVP explicitly rejects a second cancellation and never duplicates a release.
- AC-26 — Product references use `ProductId` without a Catalog aggregate.
- AC-28 — Independent domain tests.
- AC-29 — Documented HTTP contract and validation.
- AC-30 — Automated quality checks.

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
- The composite line key and Eloquent `hasMany` relation must be validated before implementation. If Eloquent cannot represent the relation cleanly, the adapter must use the query builder without changing the Domain contract.
- Domain events are recorded but not published. A future task must define Orders integration events, Outbox recording and consumers.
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

**Implementation status:** Proposed. No phase has been implemented.

**Delivered phases:** None.

**Verification evidence:** Not applicable until implementation starts.

**Open items:**

- OD-001 remains `Open` and blocks order confirmation.
- OD-006 remains `Open` and blocks automatic reservation retries.
- OD-002 remains `Open`; it does not block this task.
- OD-005 remains `Deferred`; Orders uses opaque `ProductId` references.

No implementation may start until the implementation plan and each phase are explicitly approved.
