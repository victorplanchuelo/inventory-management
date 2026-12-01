---
name: "orders-domain-and-application-foundation"
description: "Implement the Orders MVP: an Order aggregate with consolidated lines, explicit lifecycle transitions, Orders-owned persistence, create/retrieve/cancel application use cases and HTTP endpoints, while deferring confirmation and Inventory reservation coordination."
created_at: "2026-12-01T21:45:01Z"
status: "Proposed"

created_by:
  tool: "OpenCode"
  model:
    name: "DeepSeek V4.1 Flash Free"
    version: "4.1"
    reasoning_effort: "medium"

has_completed_all_phases: false
---

# Orders Domain and Application Foundation

## 1. Goal

Implement the first functional version of the Orders bounded context.

The MVP allows creating orders in `Pending`, retrieving an order by identifier and cancelling orders whose reservations can be handled safely by the current implementation.

The implementation must preserve bounded-context ownership: Orders owns its aggregate, tables, repository, use cases and HTTP adapters; Inventory remains the authority for stock and reservations.

Order confirmation, real Inventory reservation and payment are explicitly deferred. The domain models and tests the complete MVP state machine, but no application use case may simulate the unresolved cross-context coordination.

## 2. Context and authoritative references

- [AGENTS.md](../../../AGENTS.md): development workflow, architecture constraints, testing expectations and static-analysis rules.
- [docs/README.md](../../../docs/README.md): documentation index.
- [docs/tasks/007-orders-domain-and-application-foundation.md](../../../docs/tasks/007-orders-domain-and-application-foundation.md): source of truth for Task007 scope, contracts and acceptance criteria.
- [docs/tasks/005-orders-inventory-availability-projection.md](../../../docs/tasks/005-orders-inventory-availability-projection.md): existing Orders context, availability projection, route prefix and provider.
- [docs/tasks/006-inventory-persistence-and-stock-reservation.md](../../../docs/tasks/006-inventory-persistence-and-stock-reservation.md): Inventory persistence, reservations and batch reservation limitations.
- [docs/architecture/domain-model.md](../../../docs/architecture/domain-model.md): candidate Orders aggregate, states and invariants.
- [docs/architecture/architectural-reference.md](../../../docs/architecture/architectural-reference.md): Domain, Application, Infrastructure and API responsibilities; primitive mapping; testing strategy.
- [docs/architecture/open-decisions.md](../../../docs/architecture/open-decisions.md): OD-001, OD-002, OD-005 and OD-006.
- [docs/adr/001-modular-monolith.md](../../../docs/adr/001-modular-monolith.md): modular monolith and bounded-context ownership.
- [docs/adr/002-atomic-stock-reservation.md](../../../docs/adr/002-atomic-stock-reservation.md): Inventory reservation transaction and unresolved confirmation coordination.
- [docs/adr/004-integration-events-and-cross-context-communication.md](../../../docs/adr/004-integration-events-and-cross-context-communication.md): domain events are not integration contracts.
- [docs/adr/005-cross-context-projections.md](../../../docs/adr/005-cross-context-projections.md): projections are advisory and owned by the consumer.
- [docs/project/requirements.md](../../../docs/project/requirements.md): FR-01, FR-03, FR-04 and the pending Orders lifecycle decisions.
- [docs/project/acceptance-criteria.md](../../../docs/project/acceptance-criteria.md): AC-03, AC-04, AC-06, AC-26, AC-28, AC-29 and AC-30.
- [docs/ai/working-agreements.md](../../../docs/ai/working-agreements.md): collaboration and review rules.
- [docs/ai/implementation-log.md](../../../docs/ai/implementation-log.md): implementation record and verification commands.

Existing code to inspect before implementing:

- [src/Shared/Domain/Aggregate/AggregateRoot.php](../../../src/Shared/Domain/Aggregate/AggregateRoot.php): aggregate event recording.
- [src/Shared/Domain/Bus/Event/DomainEvent.php](../../../src/Shared/Domain/Bus/Event/DomainEvent.php): domain-event base contract.
- [src/Shared/Domain/ValueObject/Uuid.php](../../../src/Shared/Domain/ValueObject/Uuid.php): UUID Value Object base.
- [src/Shared/Domain/UuidGenerator.php](../../../src/Shared/Domain/UuidGenerator.php): identifier-generation port.
- [src/Shared/Application/Transaction/TransactionalSession.php](../../../src/Shared/Application/Transaction/TransactionalSession.php): transaction abstraction.
- [src/Shared/Infrastructure/Database/MySqlTransactionalSession.php](../../../src/Shared/Infrastructure/Database/MySqlTransactionalSession.php): MySQL transaction adapter and retry behaviour.
- [src/Shared/Infrastructure/Outbox/OutboxConnectionFactory.php](../../../src/Shared/Infrastructure/Outbox/OutboxConnectionFactory.php): default connection used by transactions and repositories.
- [src/Orders/Application/InventoryAvailability/Get/GetInventoryAvailabilityQueryHandler.php](../../../src/Orders/Application/InventoryAvailability/Get/GetInventoryAvailabilityQueryHandler.php): existing Orders query-handler shape.
- [src/Orders/Infrastructure/Api/Controllers/GetInventoryAvailabilityController.php](../../../src/Orders/Infrastructure/Api/Controllers/GetInventoryAvailabilityController.php): existing Orders controller and 404 problem response.
- [src/Orders/Infrastructure/Persistence/Repositories/MySqlInventoryAvailabilityRepository.php](../../../src/Orders/Infrastructure/Persistence/Repositories/MySqlInventoryAvailabilityRepository.php): existing Orders repository and UTC conventions.
- [src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php](../../../src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php): repository adapter style and locking conventions. Orders must not import it.
- [app/Providers/OrdersServiceProvider.php](../../../app/Providers/OrdersServiceProvider.php): Orders bindings.
- [routes/orders.php](../../../routes/orders.php): existing Orders routes.
- [bootstrap/app.php](../../../bootstrap/app.php): route prefix and command registration.
- [database/migrations/2026_11_19_000001_create_inventory_stock_items_table.php](../../../database/migrations/2026_11_19_000001_create_inventory_stock_items_table.php): migration, index and check-constraint conventions.
- [tests/Unit/Orders/OrdersUnitTestCase.php](../../../tests/Unit/Orders/OrdersUnitTestCase.php): domain/application unit-test base.
- [tests/Integration/Orders/OrdersIntegrationTestCase.php](../../../tests/Integration/Orders/OrdersIntegrationTestCase.php): existing Orders integration base. It is projection-specific; new order-persistence tests may use `RefreshDatabase` or their own cleanup.
- [tests/Api/Orders/Infrastructure/InventoryAvailability/GetInventoryAvailabilityControllerTest.php](../../../tests/Api/Orders/Infrastructure/InventoryAvailability/GetInventoryAvailabilityControllerTest.php): API feature-test conventions.
- [phpunit.xml](../../../phpunit.xml), [ecs.php](../../../ecs.php) and [phpstan.neon](../../../phpstan.neon): test suites, style and static analysis. The PHPStan baseline must not be extended.

### Current state verified during research

- The Orders context currently contains only the Inventory availability projection. There is no `Order` aggregate, order table, order line, order repository, order use case or order endpoint.
- `CommandBus::dispatch()` returns `void`. `QueryBus::ask()` returns `?Response`.
- `UuidGenerator` is bound to `RamseyUuidGenerator` in `AppServiceProvider`.
- `TransactionalSession` and the Outbox connection factory use the application default MySQL connection.
- Inventory already publishes stock events without `aggregateVersion`; Task005 handles the availability projection. Task007 must not change that behaviour.
- Inventory batch reservation rejects duplicate product lines. Orders must consolidate duplicate `ProductId` lines before any future batch reservation.
- OD-001 and OD-006 are open. OD-002 is open but does not block this task. OD-005 is deferred.
- `config/outbox.php` already allows the `orders` producer, but this task does not record or publish Orders Outbox messages.
- The existing route prefix `/orders` and `routes/orders.php` are already registered in `bootstrap/app.php`.
- The project runs MySQL 8.0.32 and enforces `CHECK` constraints.
- Task005 and Task006 are `Verified`.

### Constraints

- Orders must not read Inventory tables, Eloquent models, repositories or domain classes.
- Orders must not use the availability projection as an authorisation mechanism.
- No confirmation use case, reservation, reservation release, Payment or Catalog integration is implemented.
- No cross-context transaction or distributed transaction is introduced.
- No Order integration event or Outbox record is introduced.
- No price, currency, discount, tax, variant, customer or product-description field is introduced.
- No line modification after creation.
- No order listing, search or pagination.
- No Shared `CommandBus` contract change.
- The PHPStan baseline must not be extended.
- No commit, push or pull request is created without explicit approval.

## 3. Agreed contract decisions

### 3.1 Domain model

`Order` is an Aggregate Root with a private constructor and explicit behaviour.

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

Domain rules:

- `create()` produces a `Pending` order and records `OrderCreatedDomainEvent`.
- `confirm()` is permitted only from `Pending` and records `OrderConfirmedDomainEvent`.
- `cancel()` is permitted from `Pending` and `Confirmed` and records `OrderCancelledDomainEvent`.
- `cancel()` from `Cancelled` and every other unsupported transition throws `InvalidOrderTransitionException`.
- `reconstitute()` validates existing state and records no events.
- No public status setter exists.

Value Objects:

- `OrderId`, `ProductId` and `Quantity` extend the appropriate Shared UUID/integer Value Object conventions.
- `Quantity` rejects negative values; order lines require strictly positive quantities.
- `OrderStatus` is a string-backed enum: `pending`, `confirmed`, `cancelled`.
- `OrderStatus::canTransitionTo()` encodes exactly the approved transition table.

Lines:

- `OrderLine` is an immutable Value Object containing `ProductId` and `Quantity`.
- `OrderLines` is a collection of `OrderLine` objects.
- `OrderLines::fromPrimitives()` validates and consolidates duplicate `ProductId` entries by summing quantities.
- The first occurrence of a `ProductId` determines the line position.
- Empty line collections are rejected.
- Lines are immutable after creation.
- Line identity is exclusively `ProductId` in this MVP.
- Future variants require an explicit review of line identity and the Inventory batch reservation contract.

Domain events:

- `OrderCreatedDomainEvent` payload: `orderId`, `lines`.
- `OrderConfirmedDomainEvent` payload: `orderId`.
- `OrderCancelledDomainEvent` payload: `orderId`.
- Event names: `orders.order.created`, `orders.order.confirmed`, `orders.order.cancelled`.
- Events implement symmetric `fromPrimitives()` and `toPrimitives()`.
- Events contain no prices, customer data, credentials or Inventory state.
- They remain internal domain events; no integration-event mapping or Outbox recording is added.

### 3.2 Persistence schema

Create two Orders-owned tables. UUID identifiers use `CHAR(36)`. Date-time columns use `DATETIME` and store UTC wall-clock values.

`orders`:

| Column | Type | Constraints |
|---|---|---|
| `id` | `CHAR(36)` | Primary key |
| `status` | `VARCHAR(16)` | Not null |
| `created_at` | `DATETIME` | Not null, UTC |
| `updated_at` | `DATETIME` | Not null, UTC |

```sql
CHECK (status IN ('pending', 'confirmed', 'cancelled'))
```

`orders_order_lines`:

| Column | Type | Constraints |
|---|---|---|
| `order_id` | `CHAR(36)` | Not null, foreign key to `orders.id` |
| `product_id` | `CHAR(36)` | Not null |
| `quantity` | `BIGINT UNSIGNED` | Not null |
| `created_at` | `DATETIME` | Not null, UTC |
| `updated_at` | `DATETIME` | Not null, UTC |

```sql
PRIMARY KEY (order_id, product_id)
FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
CHECK (quantity > 0)
```

Rules:

- No separate line identifier in the MVP.
- The composite primary key enforces one line per product inside an order.
- No price, currency, discount, tax, variant, customer, product name or SKU column.
- No `aggregate_version` column.
- Lines are inserted with the order and are not modified afterwards.
- The final constraint and index names follow the existing migration conventions.

Repository contract:

```php
interface OrderRepository
{
    public function search(OrderId $id): ?Order;
    public function searchForUpdate(OrderId $id): ?Order;
    public function save(Order $order): void;
}
```

- `search()` returns the complete aggregate with lines.
- `searchForUpdate()` requires an active transaction and locks the order row; it throws `LogicException` before any query when no transaction is active.
- `save()` inserts the order and lines for a new aggregate and updates only status and `updated_at` for an existing aggregate.
- A duplicate order identifier maps to `OrderAlreadyExistsException`.
- The MySQL adapter uses the same default connection as `TransactionalSession`.
- The adapter never exposes Eloquent models, query builders or SQL to Application or Domain.
- The adapter never accesses Inventory persistence.

### 3.3 Application services

`OrderResponse` contains only the MVP response fields:

```php
namespace Manager\Orders\Application\Order;

final readonly class OrderResponse implements Response
{
    public static function fromOrder(Order $order): self;

    public function id(): string;
    public function status(): string;

    /** @return list<array{productId: string, quantity: int}> */
    public function lines(): array;

    /** @return array{id: string, status: string, lines: list<array{productId: string, quantity: int}>} */
    public function toArray(): array;
}
```

Create:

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

- Generates the `OrderId` in the Application layer.
- Builds `OrderLines` from primitives.
- Creates a `Pending` order.
- Persists the order and all lines inside one `TransactionalSession` transaction.
- Returns the generated identifier, status and consolidated lines.
- The controller never generates the identifier and never accesses the repository.

Retrieve:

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

Cancel:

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

- Opens an Orders transaction with the bounded retry policy.
- Loads the order with a row lock.
- Returns `OrderNotFoundException` when the order does not exist.
- Rejects `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException`.
- Delegates `Pending -> Cancelled` to the aggregate.
- Persists the status change and returns the updated response.
- A second cancellation of `Cancelled` throws `InvalidOrderTransitionException`.
- No reservation release is performed.

Application exception:

```php
namespace Manager\Orders\Application\Order\Cancel\Exception;

final class OrderCancellationRequiresReservationReleaseException extends RuntimeException
{
    public function __construct(private readonly OrderId $orderId);

    public function orderId(): OrderId;
    public function errorCode(): string; // order_cancellation_requires_reservation_release
}
```

`CommandBus` remains unchanged. Orders writes are Application services because the create use case must return the generated identifier and both write use cases return the updated representation.

### 3.4 API and error contract

Routes in `routes/orders.php`:

```text
POST /orders
GET  /orders/{orderId}
POST /orders/{orderId}/cancel
```

- The existing `GET /orders/inventory-availability/{productId}` route must remain first.
- `{orderId}` is constrained to a UUID.
- The create route accepts only `lines`.
- The create response is `201` with a `Location` header.
- Retrieve and cancel return the same order representation.
- No list, confirmation or line-modification endpoint is added.

Success representation:

```json
{
  "id": "9e3a0f6b-6f6a-4f6f-9f6a-2f6f6a4f6f6a",
  "status": "pending",
  "lines": [
    { "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11", "quantity": 5 }
  ]
}
```

No timestamps, prices, customer data or product descriptions are returned.

All business and HTTP errors use `application/problem+json`. A single API response helper owns the problem structures:

| HTTP | `type` suffix | `errorCode` | When |
|---|---|---|---|
| 404 | `order-not-found` | `order_not_found` | The order does not exist. |
| 409 | `invalid-order-transition` | `invalid_order_transition` | The requested transition is not permitted, including a repeated cancellation. |
| 409 | `order-cancellation-requires-reservation-release` | `order_cancellation_requires_reservation_release` | The order is `Confirmed` and reservation release is not implemented. |
| 422 | `order-validation-failed` | `order_validation_failed` | The request body is invalid. |

Problem structure:

```json
{
  "type": "https://stockflow.example/problems/{problem}",
  "title": "Human-readable title",
  "status": 409,
  "detail": "Stable explanation of the failure.",
  "errorCode": "stable_error_code",
  "orderId": "9e3a0f6b-6f6a-4f6f-9f6a-2f6f6a4f6f6a"
}
```

Validation problems include an `errors` object with field-level messages. Order-specific problems include `orderId` when available.

### 3.5 Explicit exclusions

- No order confirmation use case or endpoint.
- No Inventory reservation or release.
- No Payment, Catalog or product descriptive data.
- No prices, currency, discounts or taxes.
- No variants, SKU-based lines or stock locations.
- No order-line modification.
- No order listing or search.
- No Orders integration events or Outbox records.
- No authentication, authorisation or idempotency key.
- No Shared `CommandBus` change.

### 3.6 Open decisions

- OD-001 remains `Open`; it blocks confirmation and reservation coordination.
- OD-006 remains `Open`; it blocks automatic reservation retries.
- OD-002 remains `Open`; Task007 does not introduce ordering or versioning.
- OD-005 remains `Deferred`; `ProductId` is an opaque external UUID.

## 4. Phases

### Phase 1: Order domain model and lifecycle

#### Description

Create the Orders domain model, its invariants, state machine and internal domain events. No database, repository, application service or HTTP endpoint is introduced in this phase.

This phase is reviewed as a Domain-only increment. It is the foundation for the persistence and API phases.

#### Public contracts

**Domain**

- `Manager\Orders\Domain\Order`.
- `Manager\Orders\Domain\OrderLine`.
- `Manager\Orders\Domain\OrderLines`.
- `Manager\Orders\Domain\ValueObject\OrderId`.
- `Manager\Orders\Domain\ValueObject\ProductId`.
- `Manager\Orders\Domain\ValueObject\Quantity`.
- `Manager\Orders\Domain\ValueObject\OrderStatus`.
- `Manager\Orders\Domain\Exception\OrderNotFoundException`.
- `Manager\Orders\Domain\Exception\OrderMustHaveAtLeastOneLineException`.
- `Manager\Orders\Domain\Exception\OrderQuantityMustBePositiveException`.
- `Manager\Orders\Domain\Exception\InvalidOrderTransitionException`.
- `Manager\Orders\Domain\Event\OrderCreatedDomainEvent`.
- `Manager\Orders\Domain\Event\OrderConfirmedDomainEvent`.
- `Manager\Orders\Domain\Event\OrderCancelledDomainEvent`.

**Tests**

- `tests/Unit/Orders/Domain/OrderTest.php`.
- `tests/Unit/Orders/Domain/OrderLineTest.php`.
- `tests/Unit/Orders/Domain/OrderLinesTest.php`.
- `tests/Unit/Orders/Domain/OrderStatusTest.php`.
- `tests/Unit/Orders/Domain/Event/OrderCreatedDomainEventTest.php`.
- `tests/Unit/Orders/Domain/Event/OrderConfirmedDomainEventTest.php`.
- `tests/Unit/Orders/Domain/Event/OrderCancelledDomainEventTest.php`.
- Object mothers under `tests/Unit/Orders/Domain/ObjectMother/`.

#### To-do actions

- [ ] Create `OrderId`, `ProductId`, `Quantity` and `OrderStatus`.
- [ ] Implement `OrderStatus::canTransitionTo()` for the approved transition table.
- [ ] Implement `OrderLine` with positive-quantity validation and primitive mapping.
- [ ] Implement `OrderLines` with empty-collection rejection and duplicate-`ProductId` consolidation.
- [ ] Implement `Order::create()`, `reconstitute()`, `confirm()` and `cancel()`.
- [ ] Reject every invalid transition through `InvalidOrderTransitionException`.
- [ ] Record the three internal domain events with the approved payloads.
- [ ] Implement symmetric `fromPrimitives()` and `toPrimitives()` for domain events.
- [ ] Add object mothers for order identifiers, products, quantities, lines and orders.
- [ ] Cover creation, consolidation, transitions, terminal cancellation, reconstitution and event round-trips.
- [ ] Do not add persistence, application services, routes or HTTP classes.

#### Verification

- [ ] `php vendor/bin/phpunit tests/Unit/Orders` passes.
- [ ] Domain tests do not boot Laravel or require MySQL.
- [ ] The full transition matrix is covered: permitted and forbidden cases.
- [ ] Duplicate lines are consolidated and the first occurrence position is preserved.
- [ ] Invalid transitions leave the order in its previous state.
- [ ] `Cancelled` is terminal.
- [ ] `Confirmed -> Cancelled` succeeds at the domain level.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the domain diff, test results and acceptance-criteria checklist for review. Do not create the database schema, application services or API in this phase. Wait for explicit approval before Phase 2.

### Phase 2: Create order end-to-end

#### Description

Implement Orders-owned persistence and the create-order use case through `POST /orders`.

This phase adds the schema, repository, application service, request validation, success response and the documented validation problem response.

#### Public contracts

**Database**

- `orders` table with `id`, `status`, `created_at`, `updated_at` and the status check.
- `orders_order_lines` table with the composite primary key, foreign key, quantity check and UTC timestamps.
- Migrations:
  - `database/migrations/2026_12_01_000001_create_orders_table.php`
  - `database/migrations/2026_12_01_000002_create_orders_order_lines_table.php`

**Domain/Application**

- `Manager\Orders\Domain\OrderRepository`.
- `Manager\Orders\Application\Order\OrderResponse`.
- `Manager\Orders\Application\Order\Create\OrderCreator::create(array $lines): OrderResponse`.
- `Manager\Orders\Domain\Exception\OrderAlreadyExistsException`.

**Infrastructure**

- `Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderEloquentModel`.
- `Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderLineEloquentModel`.
- `Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper`.
- `Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository`.
- `Manager\Orders\Infrastructure\Api\Requests\CreateOrderRequest`.
- `Manager\Orders\Infrastructure\Api\Controllers\CreateOrderController`.
- `Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse`.

**HTTP**

- `POST /orders` → `201`, `Location: /orders/{orderId}`, order representation.
- `422 application/problem+json` for invalid request bodies.
- `status` and `id` are prohibited in the request.

**Tests**

- `tests/Integration/Orders/Infrastructure/Persistence/MySqlOrderRepositoryTest.php`.
- `tests/Integration/Orders/Infrastructure/Persistence/OrdersSchemaConstraintsTest.php`.
- `tests/Unit/Orders/Application/Order/Create/OrderCreatorTest.php`.
- `tests/Api/Orders/Infrastructure/Api/CreateOrderControllerTest.php`.

#### To-do actions

- [ ] Create the two migrations with the approved columns, constraints and FK.
- [ ] Create the Eloquent models, with lines ordered deterministically.
- [ ] Create the persistence mapper for order rows, line rows and aggregate reconstruction.
- [ ] Implement `OrderRepository` and `MySqlOrderRepository`.
- [ ] Implement `search()`, `searchForUpdate()` and `save()` without exposing Eloquent outside Infrastructure.
- [ ] Implement `OrderResponse` with only `id`, `status` and `lines`.
- [ ] Implement `OrderCreator::create()` with UUID generation and a transaction.
- [ ] Insert the order and every line atomically.
- [ ] Implement `CreateOrderRequest` with the approved validation rules.
- [ ] Override validation failure rendering to return the documented 422 problem response.
- [ ] Implement `OrderProblemResponse` with the documented problem factories.
- [ ] Implement `CreateOrderController` and register `POST /orders` after the existing availability route.
- [ ] Bind the repository, mapper and `OrderCreator` in `OrdersServiceProvider`.
- [ ] Add repository, schema, application and API tests, including rollback and duplicate-line consolidation.
- [ ] Do not add confirmation, cancellation, reservation or Orders integration events.

#### Verification

- [ ] `php artisan migrate:status --env=testing` shows both new migrations as `Ran`.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] A valid create request returns 201 with a `pending` order and consolidated lines.
- [ ] Duplicate `ProductId` lines are returned as one line with the summed quantity.
- [ ] Empty lines, missing fields, non-positive quantities and malformed UUIDs return 422 `application/problem+json`.
- [ ] A line-persistence failure rolls back the order and all lines.
- [ ] No price, currency, variant, customer or product-description column exists.
- [ ] The API and repository do not access Inventory persistence.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the schema, create flow, rollback evidence, test results and acceptance-criteria checklist for review. Do not start Phase 3 until explicitly approved.

### Phase 3: Retrieve order by identifier

#### Description

Expose the persisted order through `GET /orders/{orderId}`.

This phase reuses the repository, aggregate reconstruction and response contract created in Phase 2. It does not add a list endpoint.

#### Public contracts

**Application**

- `Manager\Orders\Application\Order\Get\GetOrderQuery`.
- `Manager\Orders\Application\Order\Get\GetOrderQueryHandler::__invoke(GetOrderQuery $query): ?OrderResponse`.

**Infrastructure**

- `Manager\Orders\Infrastructure\Api\Controllers\GetOrderController`.

**HTTP**

- `GET /orders/{orderId}` → `200` with the order representation.
- `404 application/problem+json` when the order does not exist.
- Malformed identifiers that do not satisfy the UUID route constraint return 404.

**Tests**

- `tests/Unit/Orders/Application/Order/Get/GetOrderQueryHandlerTest.php`.
- `tests/Api/Orders/Infrastructure/Api/GetOrderControllerTest.php`.

#### To-do actions

- [ ] Implement `GetOrderQuery` and `GetOrderQueryHandler`.
- [ ] Implement `GetOrderController` with the documented 404 problem response.
- [ ] Register `GET /orders/{orderId}` with a UUID constraint after the existing availability route.
- [ ] Tag `GetOrderQueryHandler` as a `query_handler` in `OrdersServiceProvider`.
- [ ] Add handler and API tests for existing, missing and malformed identifiers.
- [ ] Verify the endpoint does not query Inventory tables, repositories or models.
- [ ] Do not add listing, search, pagination or filtering.

#### Verification

- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Api/Orders` passes.
- [ ] An existing order returns 200 with its identifier, status and consolidated lines.
- [ ] An unknown order returns 404 `application/problem+json` with the documented structure.
- [ ] A malformed identifier returns 404.
- [ ] The existing `/orders/inventory-availability/{productId}` route still works.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the query flow, API responses, test results and acceptance-criteria checklist for review. Do not start Phase 4 until explicitly approved.

### Phase 4: Cancel order and protect confirmed orders

#### Description

Implement cancellation for `Pending` orders through `POST /orders/{orderId}/cancel`.

The domain already permits `Confirmed -> Cancelled`. The Application must reject that transition with an explicit business error until a reliable reservation-release mechanism exists.

This phase adds row-locking, the cancellation application service, the conflict problem responses and the concurrency test.

#### Public contracts

**Application**

- `Manager\Orders\Application\Order\Cancel\OrderCanceller::cancel(string $orderId): OrderResponse`.
- `Manager\Orders\Application\Order\Cancel\Exception\OrderCancellationRequiresReservationReleaseException`.

**Infrastructure**

- `Manager\Orders\Infrastructure\Api\Controllers\CancelOrderController`.
- `OrderProblemResponse` gains the `invalid_order_transition` and `order_cancellation_requires_reservation_release` problems.

**HTTP**

- `POST /orders/{orderId}/cancel` → `200` with the cancelled order representation.
- `404 application/problem+json` for an unknown order.
- `409 application/problem+json` for an already-cancelled order.
- `409 application/problem+json` for a `Confirmed` order whose reservation release is unavailable.

**Tests**

- `tests/Unit/Orders/Application/Order/Cancel/OrderCancellerTest.php`.
- `tests/Integration/Orders/Application/OrderCancellationConcurrencyTest.php`.
- `tests/Api/Orders/Infrastructure/Api/CancelOrderControllerTest.php`.

#### To-do actions

- [ ] Implement `OrderCanceller::cancel()` with a transaction and row locking.
- [ ] Load the order with `searchForUpdate()`.
- [ ] Reject `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException`.
- [ ] Delegate `Pending -> Cancelled` to the aggregate.
- [ ] Persist the status change and return the updated `OrderResponse`.
- [ ] Map `Cancelled -> Cancelled` to `InvalidOrderTransitionException`.
- [ ] Implement the cancellation controller and the two 409 problem responses.
- [ ] Register `POST /orders/{orderId}/cancel` with a UUID constraint.
- [ ] Bind `OrderCanceller` in `OrdersServiceProvider`.
- [ ] Add tests for pending cancellation, missing order, repeated cancellation, confirmed-order rejection and transaction rollback.
- [ ] Add a real MySQL concurrency test proving that only one concurrent cancellation produces an effect and the other observes `Cancelled`.
- [ ] Do not implement reservation release, confirmation or Orders/Inventory coordination.

#### Verification

- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] A `Pending` order becomes `cancelled` and returns 200.
- [ ] A repeated cancellation returns 409 `invalid_order_transition` and does not change the order again.
- [ ] A `Confirmed` order is rejected with 409 `order_cancellation_requires_reservation_release` and remains confirmed.
- [ ] An unknown order returns 404.
- [ ] Concurrent cancellations produce one effective transition under row locking.
- [ ] No reservation is released and no Inventory code is called.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the cancellation flow, concurrency evidence, test results and acceptance-criteria checklist for review. Do not start Phase 5 until explicitly approved.

### Phase 5: Documentation and delivery closure

#### Description

Document the implemented Orders lifecycle and close the Task007 delivery record.

This phase does not add business behaviour. It makes the approved decisions, limitations and 2.0 evolution explicit and consistent with the repository indexes.

#### Public contracts

**Documentation**

- New `docs/architecture/orders-domain-and-lifecycle.md`.
- Updated `docs/architecture/domain-model.md` Orders section.
- Updated `docs/README.md`.
- Updated `docs/tasks/README.md`.
- Updated `docs/tasks/007-orders-domain-and-application-foundation.md` delivery record.
- Updated `docs/ai/implementation-log.md`.
- Updated the pending Orders lifecycle decisions in `docs/project/requirements.md` where Task007 has approved an outcome.

The architecture document must cover:

- `Order` aggregate ownership and responsibilities.
- `ProductId`-based line identity and consolidation.
- The three states and the full transition table.
- Creation in `Pending` and the separate confirmation use case.
- `Pending` cancellation.
- The Application-level guard for `Confirmed` cancellation.
- The absence of prices, currency, discounts, taxes and variants.
- The future `Money` Value Object with integer minor units and ISO 4217 currency codes.
- The future variant/SKU line identity review.
- The future Orders/Payment/Inventory integration.
- The OD-001 and OD-006 dependencies.
- The 2.0 evolution list and explicit exclusions.

#### To-do actions

- [ ] Create `docs/architecture/orders-domain-and-lifecycle.md`.
- [ ] Update the Orders section of `docs/architecture/domain-model.md` to reflect the approved MVP model.
- [ ] Update `docs/README.md` with the new task and architecture document.
- [ ] Update `docs/tasks/README.md` with Task007 status and delivery notes.
- [ ] Update the Task007 delivery record with delivered phases and verification evidence.
- [ ] Update `docs/ai/implementation-log.md` with the implementation and verification record.
- [ ] Update the resolved Orders lifecycle decisions in `docs/project/requirements.md` without marking OD-001 or OD-006 as resolved.
- [ ] Verify that the 2.0 evolution list is documented as future work and not implemented.
- [ ] Verify that OD-001, OD-002, OD-005 and OD-006 keep their correct statuses.
- [ ] Do not mark the task `Verified` without explicit technical review approval.

#### Verification

- [ ] Documentation links resolve and the indexes match the actual files.
- [ ] The documented states and transitions match the implemented Domain.
- [ ] The documented API paths, status codes and problem structures match the tests.
- [ ] The documented limitations match the Application guards.
- [ ] The 2.0 evolution is clearly separated from the MVP.
- [ ] `php vendor/bin/phpunit` passes for the full suite.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.
- [ ] The PHPStan baseline is unchanged.
- [ ] No Inventory table, model, repository or namespace is referenced from Orders production code.

#### Stop

- [ ] STOP. Present the complete diff, full-suite results, documentation consistency evidence and acceptance-criteria checklist for technical review. Leave Task007 as `Implemented (pending review)` unless the review explicitly approves `Verified`. Do not create a commit, push or pull request without explicit approval.

## 5. Pre-implementation verification gates

Close these gates before finalising the dependent phase:

- **MySQL constraints:** verify on MySQL 8.0.32 that the status and quantity `CHECK` constraints and the composite primary key behave as expected. If they do not, stop and revise the schema contract.
- **Eloquent composite line key:** verify that the `OrderEloquentModel` `hasMany` relation can read the composite-key line table reliably. If it cannot, use the query builder inside the repository and keep the Domain/Application contracts unchanged.
- **Shared connection:** verify that `MySqlOrderRepository`, `TransactionalSession` and `UuidGenerator` resolve from the application container and that the repository uses the same default connection as the transaction.
- **UUID generation:** verify that the `UuidGenerator` binding is available in unit, integration and API test environments.
- **Route order:** verify that `GET /orders/{orderId}` does not intercept `GET /orders/inventory-availability/{productId}`. Keep the availability route first or rely on the UUID constraint only after testing it.
- **Validation problem response:** verify that overriding failed validation in `CreateOrderRequest` returns `application/problem+json` and does not leak Laravel's default validation envelope.
- **Transaction retry semantics:** verify that `OrderCanceller` re-executes the closure on a retry and reloads the aggregate, rather than reusing a stale in-memory order.
- **Concurrency test environment:** verify that the existing `pcntl_fork`, independent-connection and MySQL lock-test conventions are available before Phase 4.
- **Static analysis:** confirm that the PHPStan baseline is unchanged before and after every phase.

## 6. Next step

The Task007 specification and this plan are `Proposed`.

Do not implement any phase until the plan and Phase 1 are explicitly approved.

After approval, implement Phase 1 only, present the domain diff and test evidence, and stop for review before Phase 2.
