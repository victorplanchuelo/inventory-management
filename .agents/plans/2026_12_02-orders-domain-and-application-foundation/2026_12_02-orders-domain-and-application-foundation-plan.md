---
name: "2026_12_02-orders-domain-and-application-foundation"
description: "Implement the Orders MVP in four vertical slices: create, retrieve and cancel orders with Orders-owned persistence and HTTP adapters, then close documentation."
created_at: "2026-12-02T10:18:12Z"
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

Implement the first functional version of the Orders bounded context: create orders in `Pending`, retrieve them by identifier and cancel `Pending` orders through Orders-owned persistence and HTTP adapters. Confirmation, Inventory reservations, Payment and integration events remain explicitly out of scope.

## 2. Context

### Authoritative references

- [AGENTS.md](../../../AGENTS.md): development workflow, architecture constraints, testing expectations and static-analysis rules.
- [docs/README.md](../../../docs/README.md): documentation index.
- [docs/tasks/007-orders-domain-and-application-foundation.md](../../../docs/tasks/007-orders-domain-and-application-foundation.md): source of truth for Task007 scope, contracts, limits and acceptance criteria.
- [docs/tasks/005-orders-inventory-availability-projection.md](../../../docs/tasks/005-orders-inventory-availability-projection.md): existing Orders context, availability projection, route prefix and service provider.
- [docs/tasks/006-inventory-persistence-and-stock-reservation.md](../../../docs/tasks/006-inventory-persistence-and-stock-reservation.md): Inventory persistence, reservation contracts and batch reservation limitations.
- [docs/architecture/domain-model.md](../../../docs/architecture/domain-model.md): candidate Orders aggregate, states and invariants.
- [docs/architecture/architectural-reference.md](../../../docs/architecture/architectural-reference.md): layer responsibilities, primitive mapping and testing strategy.
- [docs/architecture/open-decisions.md](../../../docs/architecture/open-decisions.md): OD-001, OD-002, OD-005 and OD-006.
- [docs/adr/001-modular-monolith.md](../../../docs/adr/001-modular-monolith.md): modular monolith and bounded-context ownership.
- [docs/adr/002-atomic-stock-reservation.md](../../../docs/adr/002-atomic-stock-reservation.md): Inventory owns its reservation transaction; confirmation coordination remains unresolved.
- [docs/adr/004-integration-events-and-cross-context-communication.md](../../../docs/adr/004-integration-events-and-cross-context-communication.md): domain events are not integration contracts.
- [docs/adr/005-cross-context-projections.md](../../../docs/adr/005-cross-context-projections.md): projections are advisory and owned by the consuming context.
- [docs/project/requirements.md](../../../docs/project/requirements.md): FR-01, FR-03, FR-04 and the pending Orders lifecycle decisions.
- [docs/project/acceptance-criteria.md](../../../docs/project/acceptance-criteria.md): AC-03, AC-04, AC-06 (partially), AC-26, AC-28, AC-29 and AC-30.
- [docs/ai/working-agreements.md](../../../docs/ai/working-agreements.md): collaboration and review rules.
- [docs/ai/implementation-log.md](../../../docs/ai/implementation-log.md): implementation record and verification commands.

### Existing code to inspect

- [src/Shared/Domain/Aggregate/AggregateRoot.php](../../../src/Shared/Domain/Aggregate/AggregateRoot.php): aggregate event recording.
- [src/Shared/Domain/Bus/Event/DomainEvent.php](../../../src/Shared/Domain/Bus/Event/DomainEvent.php): domain-event base contract.
- [src/Shared/Domain/ValueObject/Uuid.php](../../../src/Shared/Domain/ValueObject/Uuid.php): UUID Value Object base.
- [src/Shared/Domain/ValueObject/IntValueObject.php](../../../src/Shared/Domain/ValueObject/IntValueObject.php): integer Value Object base.
- [src/Shared/Domain/UuidGenerator.php](../../../src/Shared/Domain/UuidGenerator.php): identifier-generation port.
- [src/Shared/Application/Transaction/TransactionalSession.php](../../../src/Shared/Application/Transaction/TransactionalSession.php): transaction abstraction.
- [src/Shared/Infrastructure/Database/MySqlTransactionalSession.php](../../../src/Shared/Infrastructure/Database/MySqlTransactionalSession.php): MySQL transaction adapter. It retries only when an explicit attempt count is passed.
- [src/Orders/Application/InventoryAvailability/Get/GetInventoryAvailabilityQueryHandler.php](../../../src/Orders/Application/InventoryAvailability/Get/GetInventoryAvailabilityQueryHandler.php): existing Orders query-handler shape.
- [src/Orders/Infrastructure/Api/Controllers/GetInventoryAvailabilityController.php](../../../src/Orders/Infrastructure/Api/Controllers/GetInventoryAvailabilityController.php): existing Orders controller and 404 problem response.
- [src/Orders/Infrastructure/Persistence/Repositories/MySqlInventoryAvailabilityRepository.php](../../../src/Orders/Infrastructure/Persistence/Repositories/MySqlInventoryAvailabilityRepository.php): existing Orders repository and UTC conventions.
- [src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php](../../../src/Inventory/Infrastructure/Persistence/Repositories/MySqlStockItemRepository.php): repository adapter and locking conventions. Orders must not import it.
- [app/Providers/OrdersServiceProvider.php](../../../app/Providers/OrdersServiceProvider.php): Orders bindings.
- [routes/orders.php](../../../routes/orders.php): existing Orders routes.
- [bootstrap/app.php](../../../bootstrap/app.php): route prefix and command registration.
- [database/migrations/2026_11_19_000001_create_inventory_stock_items_table.php](../../../database/migrations/2026_11_19_000001_create_inventory_stock_items_table.php): migration, index and check-constraint conventions.
- [tests/Unit/Orders/OrdersUnitTestCase.php](../../../tests/Unit/Orders/OrdersUnitTestCase.php): domain/application unit-test base.
- [tests/Integration/Orders/OrdersIntegrationTestCase.php](../../../tests/Integration/Orders/OrdersIntegrationTestCase.php): existing Orders integration base. It is projection-specific; order-persistence tests may use `RefreshDatabase` or their own cleanup.
- [tests/Api/Orders/Infrastructure/InventoryAvailability/GetInventoryAvailabilityControllerTest.php](../../../tests/Api/Orders/Infrastructure/InventoryAvailability/GetInventoryAvailabilityControllerTest.php): API feature-test conventions.
- [phpunit.xml](../../../phpunit.xml), [ecs.php](../../../ecs.php) and [phpstan.neon](../../../phpstan.neon): test suites, style and static analysis. The PHPStan baseline must not be extended.

### Current state verified during research

- The Orders context currently contains only the Inventory availability projection. There is no `Order` aggregate, order table, order line, order repository, order use case or order endpoint.
- `CommandBus::dispatch()` returns `void`; `QueryBus::ask()` returns `?Response`.
- `UuidGenerator` is bound to `RamseyUuidGenerator`.
- `TransactionalSession` uses the application default MySQL connection. Task007 writes no Outbox records.
- Inventory publishes stock events without `aggregateVersion`; Task005 handles the availability projection. Task007 must not change that behaviour.
- Inventory batch reservation rejects duplicate product lines. Orders must consolidate duplicate `ProductId` lines before any future batch reservation.
- OD-001 and OD-006 are open. OD-002 is open but does not block this task. OD-005 is deferred.
- `config/outbox.php` allows the `orders` producer, but this task does not record or publish Orders Outbox messages.
- The `/orders` route prefix and `routes/orders.php` are already registered.
- The project runs MySQL 8.0.32 and enforces `CHECK` constraints.
- Task005 and Task006 are `Verified`.

### Explicit implementation conditions

- `Quantity::MAX` is fixed at `1_000_000`. It applies to each individual quantity and to the result of consolidating duplicate lines.
- Consolidation checks the running total against `Quantity::MAX` before each addition, so no overflow can occur. The Domain throws `OrderQuantityExceedsMaximumException` and persists nothing.
- The SQL `quantity` constraint enforces both a positive value and the maximum: `CHECK (quantity >= 1 AND quantity <= 1000000)`. The literal must stay aligned with `Quantity::MAX`.
- A malformed order UUID must return `404 application/problem+json`, not Laravel's default HTML 404. The API test must assert the status, the content type and the problem body.
- `OrderCreator` and `OrderCanceller` use `TransactionalSession` with exactly one attempt (`attempts = 1`). No automatic retry is introduced, and no Inventory-specific retry mechanism is reused.
- `Pending -> Cancelled` is completed in this task. The Domain permits `Confirmed -> Cancelled`, but the Application rejects it with `OrderCancellationRequiresReservationReleaseException`.
- A second cancellation of a `Cancelled` order returns `409 invalid_order_transition` and produces no second business effect.
- Concurrency is tested with real MySQL and independent connections. No artificial sleeps are used to force the interleaving.
- Domain events are recorded in the aggregate only. They are not dispatched, persisted or published, and no Orders integration event or Outbox record is introduced.
- AC-06 is partially covered: Task007 defines the repeated-cancellation policy and prevents a second business effect, but stock-release deduplication belongs to the future reservation-release task.
- No confirmation use case, Inventory reservation, reservation release, Payment, Catalog, price, currency, variant or order listing is introduced.
- No Shared `CommandBus` change is introduced.
- The PHPStan baseline must not be extended.
- No commit, push or pull request is created without explicit approval.

## 3. Phases

### Phase 1: Create order end-to-end

#### Description

Deliver `POST /orders` as a complete vertical slice: Domain creation and line consolidation, Orders-owned schema and repository insert, Application use case, HTTP validation and success/error responses. At the end of this phase a client can create a real `Pending` order and receive the consolidated representation.

#### Public contracts

**Created - Domain**

- `Manager\Orders\Domain\Order` with `create(OrderId $id, OrderLines $lines): self`, `id(): OrderId`, `lines(): OrderLines` and `status(): OrderStatus`.
- `Manager\Orders\Domain\OrderLine` with `productId()`, `quantity()`, `fromPrimitives()` and `toPrimitives()`.
- `Manager\Orders\Domain\OrderLines` with `create()`, `fromPrimitives()`, `all()` and `toPrimitives()`.
- `Manager\Orders\Domain\ValueObject\OrderId`, `ProductId`, `Quantity` (`public const int MAX = 1_000_000`) and `OrderStatus` (`pending`, `confirmed`, `cancelled`).
- `Manager\Orders\Domain\Exception\OrderMustHaveAtLeastOneLineException`.
- `Manager\Orders\Domain\Exception\OrderQuantityMustBePositiveException`.
- `Manager\Orders\Domain\Exception\OrderQuantityExceedsMaximumException`.
- `Manager\Orders\Domain\Exception\OrderAlreadyExistsException`.
- `Manager\Orders\Domain\Event\OrderCreatedDomainEvent` with `orderId` and `lines`.
- `Manager\Orders\Domain\OrderRepository::add(Order $order): void`.

**Created - Application**

- `Manager\Orders\Application\Order\OrderResponse` with `id()`, `status()`, `lines()` and `toArray()`.
- `Manager\Orders\Application\Order\Create\OrderCreator::create(array $lines): OrderResponse`.

**Created - Persistence**

- `database/migrations/2026_12_01_000001_create_orders_table.php`.
- `database/migrations/2026_12_01_000002_create_orders_order_lines_table.php`.
- `Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderEloquentModel`.
- `Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderLineEloquentModel`.
- `Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper` with the write path.
- `Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository::add()`.

**Created - HTTP**

- `Manager\Orders\Infrastructure\Api\Requests\CreateOrderRequest`.
- `Manager\Orders\Infrastructure\Api\Controllers\CreateOrderController`.
- `Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse` with the 422 validation and `order_quantity_exceeds_maximum` factories.
- `POST /orders` route returning `201` with `Location: /orders/{orderId}`.

**Created - Tests**

- `tests/Unit/Orders/Domain/OrderTest.php`: creation starts `Pending`; empty lines rejected; no public status setter.
- `tests/Unit/Orders/Domain/OrderLinesTest.php`: positive quantities; zero and negative rejected; quantities above max rejected; duplicate consolidation; first occurrence preserved; consolidation overflow rejected without wrapping.
- `tests/Unit/Orders/Domain/OrderLineTest.php`: primitive mapping round-trip.
- `tests/Unit/Orders/Domain/OrderStatusTest.php`: the three status values and their stable string values.
- `tests/Unit/Orders/Domain/Event/OrderCreatedDomainEventTest.php`: payload and symmetric primitive round-trip.
- `tests/Unit/Orders/Application/Order/Create/OrderCreatorTest.php`: identifier generation; `Pending` creation; `add()` inside the transaction; response with consolidated lines; no persistence when the Domain rejects input.
- `tests/Integration/Orders/Infrastructure/Persistence/MySqlOrderRepositoryTest.php`: `add()` round-trip; duplicate identifier; line ordering; UTC timestamps.
- `tests/Integration/Orders/Infrastructure/Persistence/OrderSchemaConstraintsTest.php`: status check; quantity check for zero, negative and above maximum; technical primary key; unique product and position keys; foreign key.
- `tests/Api/Orders/Infrastructure/Api/CreateOrderControllerTest.php`: 201 and `Location`; consolidated response; duplicate lines; 422 for empty, missing, malformed UUID, non-positive and above-maximum quantities; consolidation overflow returns 422 `order_quantity_exceeds_maximum`.

**Modified**

- `app/Providers/OrdersServiceProvider.php`: repository, mapper and `OrderCreator` bindings.
- `routes/orders.php`: add `POST /orders` after the existing inventory-availability route.

#### To-do actions

- [ ] Create `OrderId`, `ProductId`, `Quantity` with `MAX = 1_000_000`, and `OrderStatus` with `pending`, `confirmed`, `cancelled`.
- [ ] Implement `OrderLine` and `OrderLines` with positive-quantity validation and primitive mapping.
- [ ] Consolidate duplicate `ProductId` lines, preserving first-occurrence order.
- [ ] Check the running total against `Quantity::MAX` before each addition and throw `OrderQuantityExceedsMaximumException` on overflow.
- [ ] Implement `Order::create()` as unconditionally `Pending` and record `OrderCreatedDomainEvent` in memory.
- [ ] Implement `OrderResponse` with only `id`, `status` and `lines`.
- [ ] Create the `orders` and `orders_order_lines` migrations with the status check and `CHECK (quantity >= 1 AND quantity <= 1000000)`.
- [ ] Create the Eloquent models and write-side persistence mapper, ordering lines deterministically.
- [ ] Implement `OrderRepository::add()` and `MySqlOrderRepository::add()` without exposing Eloquent outside Infrastructure. Map duplicate identifiers to `OrderAlreadyExistsException`.
- [ ] Implement `OrderCreator::create()` with `UuidGenerator`, `TransactionalSession::execute()` and a single attempt.
- [ ] Insert the order and every line atomically.
- [ ] Implement `CreateOrderRequest` with the approved validation rules, including quantity range `1..1000000`, at least one line, a valid UUID per product and prohibition of `status`/`id` inputs.
- [ ] Implement `OrderProblemResponse` with the documented 422 problem structures.
- [ ] Override validation failure rendering so it returns `application/problem+json` instead of Laravel's default envelope.
- [ ] Implement `CreateOrderController`, register `POST /orders` and keep the availability route first.
- [ ] Bind the repository, mapper and `OrderCreator` in `OrdersServiceProvider`.
- [ ] Add the unit, integration and API tests listed above.
- [ ] Do not add confirmation, retrieval, cancellation, reservations or Orders integration events.

#### Verification

- [ ] `php artisan migrate:status --env=testing` shows both new migrations as `Ran`.
- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] A valid create request returns 201, `Location` and a consolidated `pending` order.
- [ ] Duplicate `ProductId` lines produce one line with the summed quantity.
- [ ] Individual and consolidated quantities above `1000000` are rejected by Domain/API and the SQL check rejects direct writes above the limit.
- [ ] A line-persistence failure rolls back the order and all lines.
- [ ] No price, currency, variant, customer or product-description column exists.
- [ ] The API and repository do not access Inventory persistence.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the create-order diff, migration evidence, test results and acceptance-criteria checklist for review. Suggest a commit message. Do not start Phase 2 until explicitly approved.

### Phase 2: Retrieve order by identifier

#### Description

Deliver `GET /orders/{orderId}` as a complete vertical slice: read the aggregate from Orders persistence, reconstruct it in the Domain, expose it through a query handler and return the same representation used by creation. At the end of this phase a client can retrieve a previously created order.

#### Public contracts

**Created - Domain**

- `Manager\Orders\Domain\Order::reconstitute(OrderId $id, OrderLines $lines, OrderStatus $status): self`.
- `Manager\Orders\Domain\OrderRepository::search(OrderId $id): ?Order`.

**Created - Application**

- `Manager\Orders\Application\Order\Get\GetOrderQuery`.
- `Manager\Orders\Application\Order\Get\GetOrderQueryHandler::__invoke(GetOrderQuery $query): ?OrderResponse`.

**Created - HTTP**

- `Manager\Orders\Infrastructure\Api\Controllers\GetOrderController`.
- `GET /orders/{orderId}` route.
- Controller-level identifier validation returning `404 application/problem+json` for malformed identifiers.

**Created - Tests**

- `tests/Unit/Orders/Application/Order/Get/GetOrderQueryHandlerTest.php`: existing order returns `OrderResponse`; missing order returns `null`.
- `tests/Api/Orders/Infrastructure/Api/GetOrderControllerTest.php`: 200 with persisted order; 404 for unknown order; malformed UUID returns 404 with `Content-Type: application/problem+json` and a problem body, not HTML.

**Modified - Tests**

- `tests/Unit/Orders/Domain/OrderTest.php`: add `reconstitute()` preserves status and lines and records no events.
- `tests/Integration/Orders/Infrastructure/Persistence/MySqlOrderRepositoryTest.php`: add `search()` round-trip preserving identifier, status and lines; UTC timestamps.

**Modified**

- `Manager\Orders\Domain\Order`: add `reconstitute()`.
- `Manager\Orders\Domain\OrderRepository`: add `search()`.
- `Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository`: implement `search()`.
- `Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper`: add the read/reconstruction path.
- `Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse`: add the `order_not_found` problem.
- `app/Providers/OrdersServiceProvider.php`: bind and tag `GetOrderQueryHandler`.
- `routes/orders.php`: add `GET /orders/{orderId}` after the availability route.

#### To-do actions

- [ ] Implement `Order::reconstitute()` with state validation and no domain-event recording.
- [ ] Implement `OrderRepository::search()` and `MySqlOrderRepository::search()`.
- [ ] Extend `OrderPersistenceMapper` to reconstruct `Order`, `OrderLines` and `OrderLine` from persistence.
- [ ] Implement `GetOrderQuery` and `GetOrderQueryHandler`.
- [ ] Implement `GetOrderController` with the 200 and 404 problem responses.
- [ ] Register `GET /orders/{orderId}` after the existing availability route.
- [ ] Validate the `{orderId}` value in the controller and return `404 application/problem+json` for malformed identifiers, not Laravel's default HTML 404.
- [ ] Tag `GetOrderQueryHandler` as a `query_handler` in `OrdersServiceProvider`.
- [ ] Add the handler, repository and API tests listed above.
- [ ] Assert in the malformed-UUID test both the 404 status and the `application/problem+json` content type.
- [ ] Verify the endpoint does not query Inventory tables, repositories or models.
- [ ] Do not add listing, search, pagination or filtering.

#### Verification

- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] An existing order returns 200 with its identifier, status and consolidated lines.
- [ ] An unknown order returns 404 `application/problem+json` with the documented structure.
- [ ] A malformed identifier returns 404 `application/problem+json`, with a test asserting status, content type and body.
- [ ] The existing `/orders/inventory-availability/{productId}` route still works.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the retrieval flow, API responses, malformed-UUID evidence, test results and acceptance-criteria checklist for review. Suggest a commit message. Do not start Phase 3 until explicitly approved.

### Phase 3: Cancel order, guard confirmed orders and prove concurrency

#### Description

Deliver `POST /orders/{orderId}/cancel` as a complete vertical slice: Domain state transitions, row-locked Application cancellation, Orders persistence update, HTTP conflicts and a real-MySQL concurrency test. At the end of this phase a `Pending` order can be cancelled once, repeated cancellation is rejected, and `Confirmed` cancellation is blocked by explicit Application policy.

#### Public contracts

**Created - Domain**

- `Manager\Orders\Domain\ValueObject\OrderStatus::canTransitionTo()` with the complete approved matrix.
- `Manager\Orders\Domain\Order::confirm(): void`.
- `Manager\Orders\Domain\Order::cancel(): void`.
- `Manager\Orders\Domain\Event\OrderConfirmedDomainEvent` with `orderId`.
- `Manager\Orders\Domain\Event\OrderCancelledDomainEvent` with `orderId`.
- `Manager\Orders\Domain\Exception\InvalidOrderTransitionException`.
- `Manager\Orders\Domain\Exception\OrderNotFoundException`.
- `Manager\Orders\Domain\OrderRepository::searchForUpdate(OrderId $id): ?Order`.
- `Manager\Orders\Domain\OrderRepository::save(Order $order): void`.

**Created - Application**

- `Manager\Orders\Application\Order\Cancel\OrderCanceller::cancel(string $orderId): OrderResponse`.
- `Manager\Orders\Application\Order\Cancel\Exception\OrderCancellationRequiresReservationReleaseException`.

**Created - HTTP**

- `Manager\Orders\Infrastructure\Api\Controllers\CancelOrderController`.
- `POST /orders/{orderId}/cancel` route.
- `409 invalid_order_transition` and `409 order_cancellation_requires_reservation_release` problems.
- Controller-level identifier validation returning `404 application/problem+json` for malformed identifiers on cancellation.

**Created - Tests**

- `tests/Unit/Orders/Domain/Event/OrderConfirmedDomainEventTest.php`: payload and symmetric primitive round-trip.
- `tests/Unit/Orders/Domain/Event/OrderCancelledDomainEventTest.php`: payload and symmetric primitive round-trip.
- `tests/Unit/Orders/Application/Order/Cancel/OrderCancellerTest.php`: cancels `Pending`; persists with `save()`; rejects `Confirmed` without saving; rejects `Cancelled` without saving; unknown order throws `OrderNotFoundException`; transaction failure propagates with a single attempt and no repeated effect.
- `tests/Integration/Orders/Application/OrderCancellationConcurrencyTest.php`: real MySQL; independent connections; two concurrent cancellations; only one effective transition; the other observes `Cancelled`; no artificial sleeps.
- `tests/Api/Orders/Infrastructure/Api/CancelOrderControllerTest.php`: cancel `Pending` returns 200; repeated cancellation returns 409 `invalid_order_transition` and does not change the order; `Confirmed` returns 409 `order_cancellation_requires_reservation_release` and remains confirmed; unknown order returns 404; malformed UUID returns 404 `application/problem+json`.

**Modified - Tests**

- `tests/Unit/Orders/Domain/OrderStatusTest.php`: every permitted and forbidden transition.
- `tests/Unit/Orders/Domain/OrderTest.php`: `Pending -> Confirmed`; `Pending -> Cancelled`; `Confirmed -> Cancelled`; `Cancelled` terminal; invalid transitions leave state unchanged; `Confirmed -> Pending` and `Confirmed -> Confirmed` rejected; confirmed/cancelled events recorded.
- `tests/Integration/Orders/Infrastructure/Persistence/MySqlOrderRepositoryTest.php`: `save()` updates only status and `updated_at`; does not insert or modify lines; missing order throws `OrderNotFoundException`; `searchForUpdate()` throws `LogicException` without an active transaction.

**Modified**

- `Manager\Orders\Domain\ValueObject\OrderStatus`: add `canTransitionTo()`.
- `Manager\Orders\Domain\Order`: add `confirm()` and `cancel()`.
- `Manager\Orders\Domain\OrderRepository`: add `searchForUpdate()` and `save()`.
- `Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository`: implement locking and status update.
- `Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper`: support status persistence.
- `Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse`: add the two 409 problems.
- `app/Providers/OrdersServiceProvider.php`: bind `OrderCanceller`.
- `routes/orders.php`: add `POST /orders/{orderId}/cancel`.

#### To-do actions

- [ ] Implement `OrderStatus::canTransitionTo()` for the approved transition table.
- [ ] Implement `Order::confirm()` and `Order::cancel()`, recording the corresponding internal domain events.
- [ ] Reject every invalid transition with `InvalidOrderTransitionException` and leave the previous state unchanged.
- [ ] Implement `OrderRepository::searchForUpdate()` and `save()`, plus the MySQL adapter.
- [ ] Make `searchForUpdate()` throw `LogicException` before any query when no transaction is active.
- [ ] Make `save()` update only status and `updated_at`, never insert and never modify lines; check existence explicitly, treat an unchanged status as a no-op and map a missing order to `OrderNotFoundException`.
- [ ] Implement `OrderCanceller::cancel()` with `TransactionalSession::execute()` and exactly one attempt.
- [ ] Load the order with `searchForUpdate()`, delegate `Pending -> Cancelled` to the aggregate and persist with `save()`.
- [ ] Reject `Confirmed` orders with `OrderCancellationRequiresReservationReleaseException` before saving.
- [ ] Map a second cancellation of a `Cancelled` order to `InvalidOrderTransitionException` with no second business effect.
- [ ] Implement `CancelOrderController` and the 404/409 problem responses.
- [ ] Register `POST /orders/{orderId}/cancel`.
- [ ] Validate the `{orderId}` value in the controller and return `404 application/problem+json` for malformed identifiers.
- [ ] Bind `OrderCanceller` in `OrdersServiceProvider`.
- [ ] Add the unit, integration, concurrency and API tests listed above.
- [ ] Use real MySQL connections and independent connections for the concurrency test. Hold the row from a third connection and observe both workers waiting on its lock before releasing it. Do not use artificial sleeps as synchronization.
- [ ] Do not implement reservation release, confirmation endpoint, automatic retries or Orders/Inventory coordination.

#### Verification

- [ ] `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders` passes.
- [ ] A `Pending` order becomes `cancelled` and returns 200.
- [ ] Repeated cancellation returns 409 `invalid_order_transition`, preserves the cancelled state and produces no second business effect.
- [ ] A `Confirmed` order is rejected with 409 `order_cancellation_requires_reservation_release` and remains confirmed.
- [ ] An unknown order returns 404.
- [ ] A malformed UUID on cancellation returns 404 `application/problem+json`, with a test asserting status, content type and body.
- [ ] Concurrent cancellations on real MySQL produce one effective transition without artificial waits.
- [ ] No reservation is released and no Inventory code is called.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.

#### Stop

- [ ] STOP. Present the cancellation flow, concurrency evidence, test results and acceptance-criteria checklist for review. Suggest a commit message. Do not start Phase 4 until explicitly approved.

### Phase 4: Documentation and delivery closure

#### Description

Document the implemented Orders lifecycle and close the Task007 delivery record. This phase adds no business behaviour; it aligns the architecture documentation, task indexes and implementation log with the code delivered in Phases 1 to 3.

#### Public contracts

**Created - Documentation**

- `docs/architecture/orders-domain-and-lifecycle.md` covering aggregate ownership, line identity, consolidation maximum, states, transitions, creation in `Pending`, cancellation policy, AC-06 partial coverage, absence of commercial data, and the deferred 2.0 capabilities.

**Modified - Documentation**

- `docs/architecture/domain-model.md`: Orders section reflects the implemented model.
- `docs/README.md`: index includes the new architecture document.
- `docs/tasks/README.md`: Task007 status and the four-phase delivery note.
- `docs/tasks/007-orders-domain-and-application-foundation.md`: delivery record, four approved phases and verification evidence.
- `docs/ai/implementation-log.md`: implementation and verification record.
- `docs/project/requirements.md`: only Orders lifecycle decisions actually closed by Task007.

#### To-do actions

- [ ] Create `docs/architecture/orders-domain-and-lifecycle.md`.
- [ ] Update the Orders section of `docs/architecture/domain-model.md`.
- [ ] Update `docs/README.md` with the new architecture document.
- [ ] Update `docs/tasks/README.md` with Task007 status and the four-phase plan.
- [ ] Update the Task007 delivery record with delivered phases and verification evidence.
- [ ] Update `docs/ai/implementation-log.md` with the implementation and verification record.
- [ ] Update only the Orders lifecycle decisions resolved by Task007 in `docs/project/requirements.md`.
- [ ] State clearly that AC-06 is partially covered: the repeated-cancellation policy is implemented, but stock-release deduplication remains for the future reservation-release task.
- [ ] Document that domain events are recorded in memory only and are not dispatched, persisted or published.
- [ ] Document that transactions use a single attempt and no retry policy is assumed.
- [ ] Document `Quantity::MAX = 1_000_000` and the matching SQL check.
- [ ] Verify that OD-001, OD-002, OD-005 and OD-006 keep their correct statuses.
- [ ] Do not mark the task `Verified` without explicit technical review approval.

#### Verification

- [ ] Documentation links resolve and the indexes match the actual files.
- [ ] The documented states, transitions, limits and API responses match the implementation.
- [ ] The documented cancellation guard and concurrency guarantees match the tests.
- [ ] The 2.0 evolution is clearly separated from the MVP.
- [ ] `php vendor/bin/phpunit` passes for the full suite.
- [ ] `php vendor/bin/ecs check` passes for every changed path.
- [ ] `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G` passes without new baseline entries.
- [ ] The PHPStan baseline is unchanged.
- [ ] No Inventory table, model, repository or namespace is referenced from Orders production code.

#### Stop

- [ ] STOP. Present the complete diff, full-suite results, documentation consistency evidence and acceptance-criteria checklist for technical review. Suggest a commit message. Leave Task007 as `Implemented (pending review)` unless review explicitly approves `Verified`. Do not create a commit, push or pull request without explicit approval.

## 4. Next step

All four implementation phases are complete. Task007 was verified and the technical review was approved on 2026-12-10, so the task is marked as `Verified`.

No additional implementation phase is pending under Task007.

Plan ready to ship orders without shipping the whole warehouse by 🐢 💨 (Turbotuga™, [Codely](https://codely.com)'s mascot).
