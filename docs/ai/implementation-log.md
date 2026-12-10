

# AI-Assisted Implementation Log

Use one entry per task. Keep the log brief and factual.

## Template

### YYYY-MM-DD — Task Title

**Objective**

- What behavior was intended.

**Research**

- Files inspected:
- Existing behavior:
- Reused contracts:
- Verified facts:
- Hypotheses/risks:

**Approved Plan**

- Files to create/modify:
- Design:
- Planned tests:
- Acceptance criteria:

**Implementation**

- Changes made:
- Decisions taken:
- Discarded changes and reasons:

**Verification**

- Command:
- Result:
- Environment:
- Tests not executed and reasons:

**Human Review**

- Can I explain the change without assistance?
- What would I change if I had more time?
- What technical debt remains?

---

## Log

### 2026-12-10 — Task 007: Orders Domain and Application Foundation

**Objective**

- Deliver the Orders MVP: create, retrieve and cancel orders with an Orders-owned aggregate, persistence, application use cases and HTTP API.
- Keep confirmation, Inventory reservation and reservation release out of scope.
- Record the cancellation concurrency and repeated-cancellation policy required by AC-06.

**Research**

- Files inspected: existing Orders availability projection, shared aggregate/event/UUID contracts, `TransactionalSession`, Inventory row-locking and concurrency tests, MySQL schema conventions, Task007 specification and the approved four-phase plan.
- Existing behavior: Orders already owned the advisory Inventory availability projection. No Orders aggregate, order schema or order API existed.
- Reused contracts: `AggregateRoot`, `DomainEvent`, `Uuid`, `UuidGenerator`, `TransactionalSession`, `ApiBaseController`, `QueryBus` and the configured Orders route prefix/Inbox context.
- Verified facts: MySQL 8.0, real testing database, `performance_schema.data_lock_waits` readable by the application user.
- Hypotheses/risks: line ordering and duplicate detection needed explicit database constraints; concurrency had to prove a real lock wait rather than two sequential executions.

**Approved Plan**

- Files: Orders Domain, Application, Persistence and API code; two migrations; unit, integration, concurrency and API tests; Orders provider and routes.
- Four phases: create end-to-end, retrieve by identifier, cancel with confirmed-order guard and concurrency proof, documentation closure.
- Acceptance criteria: Task007 section 11; AC-06 partial coverage.

**Implementation**

- Changes made: `Order` aggregate with `OrderLines` composition and consolidation, `Quantity::MAX = 1_000_000`, explicit `OrderStatus` transitions, internal created/confirmed/cancelled events, Orders repository and MySQL adapter, problem+json responses, and `POST /orders`, `GET /orders/{orderId}` and `POST /orders/{orderId}/cancel`.
- Persistence: `orders` and `orders_order_lines` with status and quantity checks, technical line id, unique `(order_id, product_id)` and `(order_id, position)`, ordered reads by `position`.
- Cancellation: transaction with one attempt, `searchForUpdate()` requiring an active transaction and `FOR UPDATE`, status-only `save()`, confirmed-order guard and repeated-cancellation rejection.
- Decisions taken: orders are created in `Pending`; confirmation is deferred; no commercial data; domain events stay in memory; no automatic retries; `save()` checks existence explicitly and treats an unchanged status as a no-op.
- Discarded changes and reasons: route-level UUID constraints plus a fallback were replaced by controller validation because Laravel returned its HTML 404 before the controller; a trigger-based no-op test was discarded because binary logging required SUPER privileges.

**Verification**

- Command: `php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders`
- Result: 180 tests, 817 assertions.
- Command: `php vendor/bin/phpunit`
- Result: 866 tests, all passing.
- Command: `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: no errors, baseline unchanged.
- Command: `php vendor/bin/ecs check` for every changed path
- Result: no errors.
- Concurrency: real MySQL with independent connections; a third connection holds the order row, both workers are observed waiting in `performance_schema`, and only one transition is effective. The test fails if `lockForUpdate()` is removed.
- Environment: Docker app, MySQL and RabbitMQ services.
- Tests not executed: none.

**Review Status**

- `Verified` in Task007 means that the automated checks and acceptance criteria were verified on 2026-12-10 and the technical review was approved on 2026-12-10.
- The review findings were resolved before this verification: the concurrency test now holds the order row from a third connection and proves both workers wait in `performance_schema` before releasing the lock; `save()` distinguishes an unchanged status from a missing order; and the delivery record, plan next step and phase-4 commit traceability were corrected.
- Delivery: phases committed as `1b644dc`, `a905639`, `855f667` and `70277ad`, plus the traceability fixes and this verification record, on `feature/stockflow-foundation` and pushed to `origin/feature/stockflow-foundation`; no pull request was created.

**Human Review**

- Can I explain the change without assistance? Approved during the technical review on 2026-12-10.
- What would I change if I had more time? Add explicit coverage of `Confirmed -> Pending` through the aggregate if a public path is introduced.
- What technical debt remains? Confirmation, Inventory reservation/release, Orders integration events, Outbox publication, authentication, request idempotency and order listing remain future work. AC-06 stock-release deduplication belongs to the reservation-release task.

### 2026-11-28 — Task 005 Phase 3: Fenced Snapshot Initialization and Reconciliation

**Objective**

- Implement controlled Inventory-owned snapshot export and Orders-owned snapshot import for initialization and reconciliation without stopping the live consumer or assuming permanent Outbox history.
- Repair the equal-second reconciliation flaw: a snapshot row whose Inventory `updated_at` equals the last applied event timestamp must still advance the Orders watermark.
- Resolve OD-004 with an Inventory reconciliation fence and leave Task005 as `Implemented (pending review)` awaiting human review.

**Research**

- Files inspected: `MySqlStockItemRepository`, `StockItemPersistenceMapper`, `StockItemTransaction`, all Inventory stock command handlers, `MySqlInventoryAvailabilityRepository`, `InventoryServiceProvider`, `OrdersServiceProvider`, `bootstrap/app.php`, `InventoryIntegrationTestCase`, `OrdersIntegrationTestCase`, `docs/architecture/orders-inventory-availability-projection.md`, `docs/architecture/open-decisions.md` and `docs/tasks/005-orders-inventory-availability-projection.md`.
- Existing behavior: Phases 1 and 2 were committed (`7ee84f9`, `9f9b7e5`); no snapshot export/import DTOs, readers, parsers, console commands or tests existed, and OD-004 was `Open`.
- Reused contracts: `InventoryAvailabilityRepository::apply()`, `ProjectionApplyOutcome`, `TransactionalSession`, `OutboxConnectionFactory`, `SimpleUuid`, and the `withSessionTimeZone` UTC verification pattern.
- Verified facts: `inventory_stock_items.updated_at` is assigned in UTC inside `MySqlStockItemRepository::save()` after the domain event's `occurredAt` and persisted as second-precision `DATETIME`, so `updated_at >= occurredAt` holds for every committed state; `orders_inventory_availability` enforces the strict `sourceOccurredAt > stored` watermark guard atomically.
- Flaw found: using the per-row `updated_at` as the snapshot watermark cannot repair an event and a newer Inventory state that share the same second. The import rejects the snapshot as `STALE`, and repeated exports can keep the same second indefinitely. Relaxing the strict comparison to `>=` would let an old snapshot overwrite a newer event.
- Approved protocol: an Inventory mutation fence. The export takes an exclusive lock on a single fence row, computes `generatedAt` strictly after every included row `updated_at`, holds the fence until `generatedAt + 1 second`, then commits. Every stock mutation takes a shared lock on the same row and waits while the fence is active. Included events are therefore strictly older than `generatedAt`; post-export events are strictly newer.

**Approved Plan**

- Files created/modified: Inventory fence migration, `StockMutationGate`, `MySqlStockMutationGate`, `StockItemTransaction`, snapshot DTOs, `InventoryStockSnapshotReader::readConsistent()`, `MySqlInventoryStockSnapshotReader`, `ExportInventoryStockSnapshot` and `ExportInventoryStockSnapshotCommand`; Orders `InventoryAvailabilitySnapshot`, `InvalidInventoryAvailabilitySnapshot`, `SnapshotTimestamp`, `InventoryAvailabilitySnapshotParser`, `ImportInventoryAvailabilitySnapshot`, `ImportInventoryAvailabilitySnapshotResult` and `ImportInventoryAvailabilitySnapshotCommand`; `InventoryServiceProvider`, `OrdersServiceProvider`, `bootstrap/app.php`; Inventory and Orders integration/command/unit test suites; `docs/architecture/orders-inventory-availability-projection.md`, `docs/architecture/open-decisions.md`, `docs/tasks/README.md`, `docs/tasks/005-orders-inventory-availability-projection.md` and this log.
- Design: Inventory exports `schemaVersion: 1`, a `generatedAt` fence and rows with `updated_at` as `sourceOccurredAt` using temp-file + atomic `rename()`; Orders validates the envelope, all rows, duplicate `productId` values and `sourceOccurredAt < generatedAt` before starting one `TransactionalSession` transaction, then applies every row with `generatedAt` as the watermark through `InventoryAvailabilityRepository::apply()`.
- Planned tests: Inventory snapshot export quantities, `updated_at` watermark, empty snapshot, `updated_at >= occurredAt` invariant with real command handlers, `generatedAt` strictly after every row watermark, fence row persistence, gate blocking while `fence_until` is active, real cross-transaction fence blocking in both directions, non-UTC session timezone export/import/comparison, full-write verification, atomic temp-file export and unwritable-path failure; Orders snapshot creation, stale/newer updates, equal-second repair, old snapshot versus newer event, rollback on mid-transaction failure, invalid/duplicate/watermark rejection without partial writes, idempotent re-import, concurrent live events preserved during import, and CLI import error handling.
- Acceptance criteria: `docs/tasks/005-orders-inventory-availability-projection.md`, Phase 3.

**Implementation**

- Changes made: added `inventory_stock_mutation_fence` with one seeded row and UTC `fence_until`; added `StockMutationGate` and `MySqlStockMutationGate`; made `StockItemTransaction` enter the gate before every stock operation; rewrote the Inventory snapshot reader to take the fence, read a consistent cut, set `fence_until = generatedAt + 1 second`, hold the fence and return the snapshot; implemented the export command with full-byte-count verification and atomic file publication; implemented the Orders snapshot value object, parser, import use case and command using `generatedAt` as the watermark; wired bindings; promoted `withSessionTimeZone` to `InventoryIntegrationTestCase`; added equal-second, old-snapshot, fence-blocking, watermark-validation and concurrency coverage, including two real cross-transaction fence scenarios with independent MySQL connections and `performance_schema` lock observation; updated the projection architecture document, OD-004, Task005 and the plan.
- Decisions taken: snapshot rows omit `available` and `aggregateVersion`; validation fails before opening the database transaction; the import applies `generatedAt` to every row rather than the per-row `sourceOccurredAt`; Inventory stock writes pause for roughly one to two seconds per export; exports and imports run during low traffic; all stock write paths must use `StockItemTransaction`.
- Discarded changes and reasons: no Outbox replay requirement, no cross-context database access from Orders, no new transaction abstraction, no `aggregateVersion` column/field, no PHPStan baseline changes, no relaxation of the strict Orders watermark.

**Verification**

- Command: `docker compose exec -T app php artisan migrate:status --env=testing`
- Result: all 10 migrations `Ran`, including `inventory_stock_mutation_fence`.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders`
- Result: 99 tests, 488 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Inventory`
- Result: 73 tests, 512 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: 785 tests, 3,038 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/ecs check` over all Phase 3 changed paths
- Result: OK (no errors).
- Command: `docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: OK, no errors and `phpstan-baseline.neon` unchanged.
- Coupling check: confirmed `src/Orders` contains no references to `Manager\Inventory`, `inventory_stock_items`, `inventory_stock_reservations`, `StockItemEloquentModel`, or `MySqlStockItemRepository`.
- Reconciliation evidence: equal-second snapshot repair and old-snapshot-versus-newer-event tests pass; the gate blocks stock mutations while `fence_until` is active; the export sets `fence_until = generatedAt + 1 second`.
- Fence concurrency evidence: with an open writer holding the shared fence lock, the exporter's `FOR UPDATE` request was observed in `performance_schema.data_lock_waits` blocked by that connection's `S` record lock; after the writer committed, the snapshot included its `on_hand = 15` state and `generatedAt` was later than both the row watermark and the writer's event. With the exporter holding the exclusive fence lock, the writer's shared request was observed blocked by the exporter's `X` record lock; after release, the writer committed `on_hand = 15` and its event `occurred_at` was strictly later than `generatedAt`.
- Publication evidence: the export command compares the number of bytes written with the encoded payload length and fails before `rename()` on a short write; the command test confirms the final file is complete and no temporary file remains.
- Commit: Phase 3 was committed locally as `feat(orders): initialize inventory projection from fenced snapshots`; nothing was pushed and no pull request was created.
- Environment: Docker app container with PHP 8.3.36, MySQL 8.0.32 and RabbitMQ services.
- Tests not executed and reasons: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add producer-owned aggregate versions to eliminate event-to-event second-precision ties (OD-002).
- What technical debt remains? Event-to-event equal-second ordering remains ambiguous without `aggregateVersion` (OD-002); the fence pauses Inventory stock writes briefly during export; Task005 Phase 3 is committed locally but awaits explicit approval before marking Task005 `Verified`.

### 2026-11-25 — Task 005 Phase 2: Strict Ordering and Failure Hardening

**Objective**

- Replace the Phase 1 last-arrival upsert with the strict no-version `sourceOccurredAt` ordering policy.
- Harden the consumer against malformed payloads, unsupported contracts and projection write failures, and prove first-insert and concurrent-update behavior on real MySQL.

**Research**

- Files inspected: `InboxProcessor`, `NoOrderingAggregateVersionPolicy`, `MySqlInboxStore`, `RabbitMqIntegrationEventConsumer`, the Orders subscriber and repository, the Phase 1 Orders tests, `StockReservationConcurrencyTest`, `InboxProcessorDuplicateRaceTest`, the MySQL 8.0.32 connection settings and the approved Task005 plan.
- Existing behavior: Phase 1 applied events with a last-arrival `upsert`, so an older event could overwrite a newer projection. The subscriber had no stale-outcome logging and the repository returned no outcome.
- Reused contracts: the shared Inbox transaction, permanent-failure hierarchy, `NoOrderingAggregateVersionPolicy`, `performance_schema.data_lock_waits` lock-wait observation and the existing `pcntl_fork` socket-barrier test pattern.
- Verified facts: the installed MySQL is 8.0.32 and supports the `INSERT ... VALUES (...) AS alias ON DUPLICATE KEY UPDATE` row alias; no connection option enables `PDO::MYSQL_ATTR_FOUND_ROWS`; projection timestamps use second-precision `DATETIME`; the equal-timestamp repository test returns `STALE`, which confirms the affected-row count remains `0` for an unchanged duplicate.
- Hypotheses/risks: assigning `source_occurred_at` last preserves the old watermark for every conditional assignment; concurrent first inserts serialize on the primary key and the loser must resolve through the duplicate-key path rather than fail.

**Approved Plan**

- Files created/modified: `ProjectionApplyOutcome`, the repository contract, `UpdateInventoryAvailability`, `MySqlInventoryAvailabilityRepository`, `InventoryStockProjectionSubscriber`, the repository and subscriber unit tests, the Orders consumer tests, the new ordering, concurrency and failure integration tests, the API regression, the projection architecture document, OD-002, Task005, the task index and this log.
- Design: one atomic MySQL statement compares `incoming.source_occurred_at` with the stored watermark, updates every row column conditionally, assigns `source_occurred_at` last and maps affected rows `1/2` to `APPLIED` and `0` to `STALE`. Stale projection outcomes log and still commit the Inbox record as `processed`.
- Planned tests: first insert, newer, older and equal timestamps; stale logging; repository outcomes; deterministic first-insert and update lock waits; no deadlock; rollback on write failure; malformed payload and unsupported version classification; Inbox claim failure; API behavior after a stale event.
- Acceptance criteria: `docs/tasks/005-orders-inventory-availability-projection.md`, Phase 2.

**Implementation**

- Changes made: added `ProjectionApplyOutcome` and changed the repository and update-use-case signatures; replaced the Laravel `upsert` with the conditional row-alias statement; kept the active-transaction guard; logged `orders.inventory_availability.projection.stale` with `event_id`, `product_id` and `source_occurred_at`; added ordering, concurrency and failure suites; renamed `it_should_not_acknowledge_before_the_transaction_commits` to `it_should_not_mark_the_inbox_record_processed_before_the_projection_write_finishes`; updated the projection document, OD-002, the task index and Task005.
- Decisions taken: older and equal timestamps are `STALE`; the subscriber does not change the Inbox result for a stale projection; malformed payloads remain permanent failures; unsupported names and versions remain Task04 permanent failures; the import/export snapshot work stays in Phase 3.
- Lock-wait testing: `awaitProjectionLockWait()` joins `performance_schema.data_lock_waits`, `performance_schema.threads` and `performance_schema.data_locks`, filters by the worker’s `CONNECTION_ID()` as `PROCESSLIST_ID`, and requires a waiting `RECORD` lock on `orders_inventory_availability`. This proves that the worker’s concrete connection is blocked and avoids global counters or unrelated connections. The Docker testing user receives the required `SELECT` grants in `create-testing-database.sh`.
- Discarded changes and reasons: no aggregate version, Event Sourcing, cross-context transaction, generic projection framework, Redis dependency or production snapshot tooling in this phase.

**Verification**

- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Orders tests/Unit/Orders tests/Api/Orders`
- Result: 81 tests, 381 assertions, OK. The six concurrency tests use `pcntl_fork`, fresh child MySQL connections and `performance_schema.data_lock_waits` filtered by the worker’s `PROCESSLIST_ID` to wait for a real InnoDB row-lock wait on the projection table before releasing the parent transaction; they completed without deadlock, duplicate rows or lost newer state.
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: 754 tests, 2.838 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/ecs check src/Orders tests/Unit/Orders tests/Integration/Orders tests/Api/Orders`
- Result: OK. The full-project run still reports the same 46 pre-existing legacy findings in untouched files; none belongs to a changed path.
- Command: `docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: OK, no errors and `phpstan-baseline.neon` unchanged.
- Concurrency evidence: the worker’s concrete connection was observed in `performance_schema.data_lock_waits` waiting for an `X,REC_NOT_GAP` record lock on `testing.orders_inventory_availability` while the parent held the row; the parent committed, and the worker resolved through the duplicate-key path with exactly one row. Concurrent updates always kept the state with the greatest `sourceOccurredAt`.
- Environment: Docker app container with MySQL 8.0.32 and RabbitMQ services.
- Tests not executed and reasons: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add producer-owned aggregate versions instead of relying on second-precision timestamps, which is tracked as OD-002.
- What technical debt remains? Equal-timestamp events cannot be ordered without a version; snapshot initialization and reconciliation remain pending in Phase 3; the Phase 2 changes are not committed.

### 2026-11-25 — Task 005 Phase 1: Orders Inventory Availability Projection and Advisory Endpoint

**Objective**

- Create the Orders-owned Inventory availability projection, consume the four Inventory stock events through the Orders Inbox and expose an advisory query endpoint.
- Deliver only the Phase 1 development happy path; do not make it production-ready or start Phase 2.

**Research**

- Files inspected: Task005, ADR 004 and ADR 005, the Inventory integration-event catalogue, `inbox-operations.md`, `InboxProcessor`, `NoOrderingAggregateVersionPolicy`, `IntegrationEventSubscriber`, `InboxServiceProvider`, `config/inbox.php`, the Inventory event mapper and repository timestamp handling, and the existing Inbox and API test conventions.
- Existing behavior: no Orders bounded context, provider, routes, migrations or tests existed; the Inbox infrastructure already supported per-context tables and no-ordering consumers.
- Reused contracts: `InboxProcessor`, `InboxConnectionFactory`, `TransactionalSession`, `NoOrderingAggregateVersionPolicy`, `IntegrationEventSubscriber`, `PermanentIntegrationEventFailure`, the QueryBus and the existing Outbox/Inventory event contracts.
- Verified facts: Inventory publishes no `aggregateVersion`; every Inventory payload carries the resulting `onHand`, `reserved` and `available`; the Inbox stores the optional envelope `aggregate_version` while the projection must not; `PDO::MYSQL_ATTR_FOUND_ROWS` is not enabled.
- Hypotheses/risks: last-arrival upserts can regress under out-of-order delivery; Phase 2 must replace the upsert with the strict `sourceOccurredAt` guard before production.

**Approved Plan**

- Files created/modified: both Orders migrations, `InventoryAvailability` and its repository contract, the update and get use cases, `InventoryStockProjectionSubscriber`, `InvalidInventoryStockEvent`, `MySqlInventoryAvailabilityRepository`, `OrdersServiceProvider`, `routes/orders.php`, the controller, `config/inbox.php`, `bootstrap/app.php`, `bootstrap/providers.php`, the unit/integration/API suites, the projection architecture document and the task indexes.
- Design: one projection row per product; apply every supported event inside the Inbox transaction; validate the payload and derive `available`; expose `GET /orders/inventory-availability/{productId}` with advisory metadata and a 404 Problem Details response that explicitly does not mean zero stock.
- Planned tests: domain invariants, application orchestration, subscriber mapping and validation, schema constraints, repository persistence and transaction guard, Inbox consumer atomicity and duplicates, and the advisory HTTP contract.
- Acceptance criteria: `docs/tasks/005-orders-inventory-availability-projection.md`, Phase 1.

**Implementation**

- Changes made: added `orders_inbox` with the exact Task004 schema and `orders_inventory_availability` without `aggregate_version` or persisted `available`; implemented the domain, application, persistence, integration-event and API layers; registered the Orders context and provider; documented the projection, ordering limitation and API contract; updated the Task005 status to `In progress (Phase 1 pending review)`.
- Decisions taken: the repository requires an active transaction and throws before any query otherwise; the subscriber uses `NoOrderingAggregateVersionPolicy`; malformed events throw `InvalidInventoryStockEvent`; the endpoint never queries Inventory data; the 404 response is advisory and explicitly warns that absence is not zero stock.
- Discarded changes and reasons: no cross-context query, generic projection framework, Event Sourcing, Redis dependency or order-confirmation behavior; no `aggregateVersion` column or field; no baseline changes.

**Verification**

- Command: `docker compose exec -T app php artisan migrate --env=testing --force`
- Result: both Orders migrations ran successfully; `migrate:status` reports them as `Ran`.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Orders tests/Integration/Orders tests/Api/Orders`
- Result: 57 tests, 227 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: 730 tests, 2.683 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/ecs check` over every changed path
- Result: OK. The full-project run still reports the same 46 pre-existing legacy findings in untouched files; none belongs to a changed path.
- Command: `docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: OK, no errors and `phpstan-baseline.neon` unchanged.
- Repository searches confirmed that Orders production code references no Inventory table, repository, Eloquent model or namespace.
- Environment: Docker app container with MySQL and RabbitMQ services.
- Tests not executed and reasons: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add the strict `sourceOccurredAt` guard and real concurrency coverage in Phase 2, then snapshot initialization in Phase 3.
- What technical debt remains? Phase 1 can regress under out-of-order delivery and must not be deployed to production; OD-002 remains open; Phases 2 and 3 are pending; the Phase 1 commit is created only after explicit approval.

### 2026-11-24 — Task 006 Phase 4: Multi-Product Reservations and Delivery Closure

**Objective**

- Deliver atomic multi-product reservations with deterministic lock ordering, batch-level retry verification and the final Inventory integration-event catalogue.
- Close Task006 documentation without marking it `Verified` before the explicit technical review approval.

**Research**

- Files inspected: the single-product reservation handlers, `StockItemTransaction`, `MySqlTransactionalSession`, `StockItemExclusiveReader`, `MySqlStockItemRepository`, the integration-event mapper and recorder, `InventoryServiceProvider`, the Phase 2 retry tests, the Phase 3 concurrency tests, Task006, ADR 004, the open-decisions register and the existing Outbox and Inbox documentation.
- Existing behavior: reservations supported one product per command; `StockItemTransaction` retries the operation callback up to three attempts and records events only after a successful callback; the Outbox mapper already supported the four Inventory events.
- Reused contracts: `StockItemExclusiveReader`, `StockItemTransaction`, `TransactionalSession`, `OutboxRecorder`, `StockItemIntegrationEventMapper` and the existing domain events. No new repository, transaction or publisher abstraction was introduced.
- Verified facts: `MySqlTransactionalSession` relies on Laravel's transaction retry for concurrency errors; pre-generated reservation identifiers survive callback retries because they are created before `StockItemTransaction::execute()`; `information_schema.processlist` is not needed for the batch retry tests because the failure is injected through a repository decorator.
- Hypotheses/risks: sorting by `productId` before locking prevents reversed-order batches from deadlocking; a retried batch must reload fresh aggregates and reuse the prepared identifiers, otherwise it can duplicate reservations or change their identity.

**Approved Plan**

- Files created/modified: `ReserveStockLine`, `ReserveStockBatchCommand`, `ReserveStockBatchCommandHandler` and its validation exceptions, `InventoryServiceProvider`, the batch handler unit test, `StockBatchReservationTest`, `StockBatchRetryTest`, test support classes, `docs/architecture/inventory-integration-events.md`, `docs/README.md`, `docs/architecture/open-decisions.md`, `docs/tasks/README.md`, the Task006 document and this log.
- Design: validate and deduplicate the request before persistence; generate one reservation identifier per line before the transaction; sort by `productId`; load every stock item through `readByProductIdForUpdate()` in sorted order; reserve every aggregate before saving any of them; save all aggregates and return them from the single `StockItemTransaction` callback so their events are recorded together.
- Planned tests: handler orchestration, validation and ordering; atomic multi-product commit and rollback; one Outbox record per product; concurrent reversed-order batches; retry with fresh reloads and stable identifiers; exhausted retries; no retry for business failures.
- Acceptance criteria: `docs/tasks/006-inventory-persistence-and-stock-reservation.md`, Phase 4.

**Implementation**

- Changes made: added the batch application contract and handler; tagged the handler as `command_handler`; added the unit suite, the atomicity and concurrency integration suite and the retry integration suite; documented the four Inventory integration events, the envelope, mapping, ordering limitations and Outbox guarantees; marked OD-003 Decided and added OD-006 as Open; recorded the implementation status in the task index and Task006 without marking it Verified.
- Decisions taken: empty batches and duplicate products fail before any persistence access; every line is validated and prepared before the transaction; the batch returns no synchronous result; all reservations are applied before any aggregate is saved; reservation identifiers are generated once per line and reused across transaction retries.
- Discarded changes and reasons: no batch-specific repository, transaction coordinator or publisher; no aggregate versioning or Event Sourcing; no Orders, Catalog or User persistence access; no cross-context transaction or generic workflow engine.

**Verification**

- Command: `docker compose exec -T app php artisan migrate:status --env=testing`
- Result: all migrations ran, including the Inventory stock-item and stock-reservation migrations.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Inventory/Application/ReserveStockBatch`
- Result: 9 tests, 47 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Inventory/Application/StockBatchReservationTest.php tests/Integration/Inventory/Application/StockBatchRetryTest.php`
- Result: 8 tests, 125 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Inventory tests/Integration/Inventory tests/Integration/Shared/Infrastructure/Outbox`
- Result: 300 tests, 1.301 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: 673 tests, 2.457 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/ecs check` over every changed path
- Result: OK. The full-project run still reports the same 46 pre-existing legacy findings in untouched files; none belongs to a changed path.
- Command: `docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: OK, no errors and `phpstan-baseline.neon` unchanged.
- Concurrent evidence: both reversed-order batch workers completed in a single transaction attempt each and persisted four reservations plus four `inventory.stock_reserved` Outbox records.
- Command: `php artisan tinker` over `app()->tagged('command_handler')`
- Result: `ReserveStockBatchCommandHandler` is tagged together with the existing Inventory handlers.
- Command: repository searches for Orders, Catalog and User persistence references in Inventory and for Redis, Event Sourcing, workflow or saga references in the new code
- Result: no matches.
- Environment: Docker app container with MySQL 8.0.32; `pcntl` available for the concurrent batch test.
- Tests not executed and reasons: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add a consumer-side projection test once an Inventory consumer exists.
- What technical debt remains? OD-001, OD-002 and OD-006 remain open; Phase 4 and the documentation changes are not committed; Task006 remains `Implemented (pending review)`.

### 2026-11-23 — Task 006 Phase 3: Row-Locked Reservation and Release with Outbox

**Objective**

- Deliver single-product `ReserveStock` and `ReleaseStock` operations with row-level locking, atomic persistence, Outbox recording and real MySQL concurrency tests.
- Stop for review before multi-product reservations.

**Research**

- Files inspected: both Phase 3 command handlers and commands, `StockItemExclusiveReader`, `MySqlStockItemRepository`, `StockItemTransaction`, `StockItemIntegrationEventMapper`, `StockItemIntegrationEventRecorder`, `StockReservedDomainEvent`, `ReservationReleasedDomainEvent`, `InventoryServiceProvider`, the Phase 2 atomicity tests, `MySqlStockItemRepositoryTest`, `InboxProcessorDuplicateRaceTest`, `InventoryIntegrationTestCase` and the Task006 Phase 3 contract.
- Existing behavior: both handlers read through non-locking repository searches and saved outside any transaction; the mapper only supported registration and addition.
- Reused contracts: the existing `StockItemExclusiveReader`, `StockItemTransaction`, `TransactionalSession`, `OutboxRecorder` and domain events. No new repository, transaction or publisher abstraction was introduced.
- Verified facts: `readByReservationIdForUpdate()` locks the owning stock item before loading its reservations; both reservation events expose `orderId`, `reservationId`, the operation quantity, the resulting `onHand` and `reserved`; `StockItemTransaction` records events only after a successful callback and retries by re-executing the callback.
- Hypotheses/risks: a release must lock through the reservation's owning stock item so it cannot race a competing operation; generated reservation identifiers must be created before the transaction so retries do not change identity.

**Approved Plan**

- Files modified/created: `StockItemIntegrationEventMapper`, both Phase 3 command handlers, `InventoryServiceProvider`, mapper and handler unit tests, the integration-event recorder unit test, `StockReservationAndReleaseAtomicityTest`, `StockReservationConcurrencyTest` and a test-only unsupported domain event.
- Design: map the two domain events to `inventory.stock_reserved` and `inventory.stock_released`; reserve inside `StockItemTransaction` after a locking product read; release inside the same transaction after a locking reservation read; tag both handlers as `command_handler`; keep the existing Outbox recorder as the only publisher.
- Planned tests: handler orchestration and invalid-input cases; exact mapper payloads; atomic commit and rollback for reservation and release; competing reservations; concurrent addition and reservation; lock waiting and latest-state evaluation; repeated release rejection.
- Acceptance criteria: `docs/tasks/006-inventory-persistence-and-stock-reservation.md`, Phase 3.

**Implementation**

- Changes made: extended `StockItemIntegrationEventMapper` with both integration-event contracts and payloads containing the committed state plus `orderId`, `reservationId` and the operation quantity; rewrote `ReserveStockCommandHandler` to validate and generate the reservation identifier before the transaction, lock by product, reserve, save and return the aggregate; rewrote `ReleaseStockCommandHandler` to lock by reservation, release, save and return the aggregate; tagged both handlers; rewrote their unit tests; added atomicity and `pcntl_fork` concurrency suites.
- Decisions taken: failures propagate from inside the transaction so Laravel rolls back the aggregate, counters, reservation rows and Outbox records together; business failures are not retried; release resolves and locks the owning stock item through the existing repository method; exact JSON payloads are asserted in mapper, unit and integration tests.
- Discarded changes and reasons: no locking through a new query method, because `readByReservationIdForUpdate()` already provides the required lock order; no handler-specific transaction helper or publisher; no changes to Orders, Catalog or User persistence. The previous recorder test used a reservation as its unsupported event; since both new events are now mapped, it was retargeted to assert that Outbox append failures propagate, preserving the atomicity guarantee under test.

**Verification**

- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Inventory tests/Integration/Inventory tests/Integration/Shared/Infrastructure/Outbox`
- Result: 283 tests, 1.129 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: 656 tests, 2.285 assertions, OK.
- Command: targeted `php vendor/bin/ecs check` over every changed path.
- Result: OK. Full-project ECS still reports the same 46 pre-existing legacy findings in untouched files; no changed file appears in that list.
- Command: `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: no errors; `phpstan-baseline.neon` unchanged.
- Concurrency evidence: exactly one of two competing reservations took the remaining stock; `reserved` never exceeded `on_hand`; concurrent addition and reservation persisted `on_hand = 15` with both Outbox events; a waiting reservation and a waiting release both evaluated the latest committed state after acquiring the lock; a second release was rejected with `ReservationAlreadyReleasedException`. The wait tests synchronize through `information_schema.processlist`: while the parent holds the row lock, they poll until the worker's `FOR UPDATE` statement on `inventory_stock_items` is visible, removing the fixed `usleep` and the elapsed-time assertion.
- Atomicity evidence: reservation and release commits persisted their Outbox record together; an Outbox write failure rolled back the reservation row, the released status and the counters; an insufficient-stock failure left no reservation row and no success Outbox record.
- Environment: Docker app container with MySQL 8.0.32 and `pcntl` available.
- Tests not executed: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Extract the shared fork/barrier harness before the Phase 4 batch concurrency tests.
- What technical debt remains: multi-product reservations, integration-event documentation and Task006 closure remain for Phase 4; reservation-request idempotency remains OD-006.

### 2026-11-20 — Task 006 Phase 2: Atomic Stock Registration and Addition with Outbox

**Objective**

- Connect the Inventory persistence foundation to the shared transaction and Outbox infrastructure.
- Deliver atomic `RegisterInitialStock` and `AddStock` operations with bounded retry, integration-event mapping and production UUID generation.

**Research**

- Files inspected: `TransactionalSession`, `MySqlTransactionalSession`, `OutboxMessage`, `OutboxRecorder`, `MySqlOutboxRecorder`, `OutboxConnectionFactory`, the Inventory command handlers, the four Inventory domain events, `InventoryServiceProvider`, `AppServiceProvider`, `OutboxServiceProvider`, command-handler tagging and the existing transaction/Outbox tests.
- Verified facts: all four domain events expose the resulting state required by the approved contract; Laravel retries only concurrency failures; both Inbox and Outbox providers bind `TransactionalSession`, with `OutboxServiceProvider` registered last; MySQL deadlock and lock-wait messages are recognised by Laravel; `ramsey/uuid` is already installed.
- Hypotheses/risks: Outbox recording must happen inside the transaction; retries must reload aggregates from persistence; generated identities must be created before the transaction starts.

**Approved Plan**

- Files created/modified: `TransactionalSession`, `MySqlTransactionalSession`, `RamseyUuidGenerator`, `StockItemIntegrationEventMapper`, `StockItemIntegrationEventRecorder`, `StockItemTransaction`, both Phase 2 command handlers, `InventoryServiceProvider`, `AppServiceProvider`, `OutboxServiceProvider` and the Phase 2 test suites.
- Design: the shared transaction contract accepts bounded attempts and logs every retry above the first; `StockItemTransaction` records the pending events of every returned aggregate inside the transaction; registration generates its identifier before the transaction; addition reloads its aggregate through `StockItemExclusiveReader` on every attempt.
- Planned tests: transaction retry and logging, UUID generation, integration-event mapping and recording, both handlers, atomic commit and rollback, connection identity and a forced-retry fresh-reload test.
- Acceptance criteria: `docs/tasks/006-inventory-persistence-and-stock-reservation.md`, Phase 2.

**Implementation**

- Changes made: extended the shared transaction contract and MySQL adapter; bound `UuidGenerator` to `RamseyUuidGenerator` at the top level of `AppServiceProvider::register()`; added the Inventory integration-event mapper and recorder; added `StockItemTransaction`; moved registration and addition into the transaction boundary; tagged both handlers as `command_handler`.
- Decisions taken: event mapping uses the resulting committed state and derives `available`; unsupported domain events fail with `LogicException`; the Outbox `event_id` and `occurred_at` come from the domain event; correlation and causation are omitted; non-positive stock additions fail before persistence; retries reload aggregates and never reuse mutated instances.
- Discarded changes and reasons: no second publisher, no generic Unit of Work, no event recording outside the transaction and no RabbitMQ I/O inside the transaction.

**Verification**

- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Inventory tests/Unit/Shared/Infrastructure/Uuid tests/Integration/Inventory tests/Integration/Shared/Infrastructure/Outbox`
- Result: 267 tests, 974 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Api/User`
- Result: 12 tests, 12 assertions, OK; the legacy User context and `RabbitMqEventBus` wiring remain unchanged.
- Command: targeted `php vendor/bin/ecs check` over the changed paths.
- Result: OK. Full-project ECS still reports the same 46 pre-existing legacy findings, including legacy formatting in `app/Providers/AppServiceProvider.php`; no new finding was introduced.
- Command: `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: no errors; `phpstan-baseline.neon` unchanged.
- Command: container inspection of tagged command handlers and the `UuidGenerator` binding.
- Result: both Inventory handlers are tagged and `UuidGenerator` resolves to `RamseyUuidGenerator`.
- Retry evidence: the atomicity test forces one deadlock, observes two distinct freshly loaded aggregates and two saves, and persists a single `on_hand = 15` with exactly one `inventory.stock_added` Outbox record.
- Constraints verified: no Orders, Catalog or User persistence was changed; the existing `OutboxRecorder` remains the only publisher path and the producer is `inventory`.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Extract a reusable transaction-test harness for the remaining Inventory phases.
- What technical debt remains: row-locked reservation and release operations, multi-product reservations and the public integration-event documentation remain for Phases 3–4.

### 2026-11-19 — Task 006 Phase 1: MySQL Persistence Foundation for StockItem Aggregates

**Objective**

- Persist complete `StockItem` aggregates, including active and released reservations, in Inventory-owned MySQL tables.
- Provide the domain reconstruction mechanism, Eloquent models, persistence mapper, repository adapter and transaction-bound exclusive-reader port required before transaction and Outbox integration.

**Research**

- Files inspected: `src/Inventory/Domain`, `src/Inventory/Application`, `src/Inventory/Domain/StockItemRepository.php`, `database/migrations/2026_11_10_000001_create_outbox_table.php`, `src/Shared/Infrastructure/Outbox`, `tests/Integration/Shared/Infrastructure/Outbox`, `tests/Integration/Shared/Application/Inbox/InboxProcessorDuplicateRaceTest.php`, `tests/Shared/Infrastructure/PhpUnit/InfrastructureTestCase.php`, `bootstrap/providers.php`, `ecs.php`, `phpstan.neon` and the approved Task006 plan.
- Existing behavior: `StockItem` and `StockReservation` had private constructors and no persistence adapter. Inventory had no Infrastructure layer, migrations, provider or production bindings.
- Reused contracts: `StockItemRepository`, `AggregateRoot`, `Uuid`, `Quantity`, `StockReservationStatus`, `OutboxConnectionFactory` and the existing MySQL test conventions.
- Verified facts: the project runs MySQL 8.0.32, which enforces `CHECK` constraints; `DATETIME` avoids MySQL session-timezone conversions; the default connection is shared by existing Outbox infrastructure.
- Hypotheses/risks: MySQL constraint names must be unique; reservation rows must not be deleted and reinserted because that would reset `created_at`; a retry must never reuse an aggregate mutated by a previous attempt (Phase 2 gate).

**Approved Plan**

- Files created/modified: two Inventory migrations, `StockItem::reconstitute()`, `StockReservation::reconstitute()`, Eloquent models, `StockItemPersistenceMapper`, `StockItemExclusiveReader`, `MySqlStockItemRepository`, `InventoryServiceProvider`, `bootstrap/providers.php`, Inventory integration test base and Phase 1 unit/integration tests.
- Design: Inventory-owned schema with explicit `CHECK` constraints; reconstruction validates complete aggregate state without recording events; exclusive reads require an active transaction and lock the stock-item row before loading reservations; `save()` performs explicit update-or-insert per aggregate and per reservation, preserving `created_at`; every timestamp is converted to UTC before formatting.
- Planned tests: domain reconstitution invariants, persistence round trips, reservation status preservation, duplicate product mapping, schema constraints, transaction guard, lock duration on a second connection and UTC conversion.
- Acceptance criteria: `docs/tasks/006-inventory-persistence-and-stock-reservation.md`, Phase 1.

**Implementation**

- Changes made: created `inventory_stock_items` and `inventory_stock_reservations`; added domain reconstruction with reserved/on-hand reconciliation, unique reservation identifiers and supported statuses; created models, mapper, repository and exclusive reader; registered the provider and shared connection; added MySQL integration cleanup base and Phase 1 test coverage.
- Decisions taken: private constructors validate the full state; exclusive-reader methods throw `LogicException` before querying when `transactionLevel() === 0`; locking reads resolve the stock-item row first and then load reservations with a locking read; duplicate `inventory_stock_items_product_id_unique` violations map to `StockItemAlreadyExistsException`; other unique violations are rethrown; released reservations are retained; timezone tests restore the original `@@session.time_zone`; contention tests accept only MySQL error 1205 as proof of lock waiting.
- Discarded changes and reasons: no `ON DUPLICATE KEY UPDATE`, because a product-id conflict could overwrite the wrong aggregate; no delete-and-reinsert of reservations, because it would reset `created_at`; no command-handler, Outbox, retry or integration-event changes, because those belong to later phases.

**Verification**

- Command: `docker compose exec -T app php artisan migrate --env=testing --force`
- Result: both Inventory migrations applied successfully.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Inventory tests/Integration/Inventory`
- Result: 193 tests, 427 assertions, OK.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Shared/Infrastructure/Outbox`
- Result: 46 tests, 405 assertions, OK.
- Command: targeted `php vendor/bin/ecs check` over every changed path.
- Result: OK. Full-project ECS still reports pre-existing legacy findings in untouched files.
- Command: `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: no errors; `phpstan-baseline.neon` unchanged.
- Environment: Docker app container with MySQL 8.0.32.
- Tests not executed and reasons: full-suite and RabbitMQ regression are deferred to later phases; Phase 1 does not change publication or consumption behavior.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add a dedicated mapper unit suite and reuse shared Inventory object mothers across integration tests.
- What technical debt remains: transaction coordination, Outbox recording, retry behavior, command-handler wiring and multi-product reservations remain for Phases 2–4.

### 2026-11-18 — Task 004: Inbox, Idempotent Consumers and Event Ordering

**Objective**

- Provide per-context Inbox infrastructure with idempotent integration-event consumption, duplicate suppression, contract validation, aggregate-version ordering, bounded retry/dead-letter handling, observability, retention and purge.
- Keep the Inbox independent from business projections, Event Sourcing, a generic CQRS framework and cross-context database access.

**Research**

- Files inspected: `AGENTS.md`, ADR 003/004/005, Task004, the existing Inbox application and infrastructure code, the Outbox operations tooling, RabbitMQ consumers and configurers, `config/inbox.php`, `bootstrap/app.php`, `bootstrap/providers.php`, `InboxServiceProvider`, PHPUnit/ECS/PHPStan configuration and the shared test infrastructure.
- Existing behavior: phases 1 to 3 already provided the claim-first Inbox, envelope validation, failure taxonomy, RabbitMQ topology, ordering policies and retry/dead-letter routing. Observability was limited to basic structured logs, and no Inbox status, retention or purge tooling existed.
- Reused contracts: `TransactionalSession`, `InboxStore`, `InboxProcessor`, `IntegrationEventEnvelope`, `RabbitMqIntegrationEventConsumer`, `OutboxErrorSanitizer`, Laravel's default MySQL connection and the existing command/test conventions.
- Verified facts: no production Inbox table exists; integration tests use ephemeral tables with the reference schema; `processed_at` and `outcome` are nullable only for in-flight claims; the CHECK constraint does not prove commit completeness.
- Hypotheses/risks: logging raw exception messages could leak secrets or allow log forging, so all failure messages are sanitized; a default retention duration would be unsafe, so purge fails closed unless a positive window is configured; a shared Inbox table would violate context ownership, so maintenance is explicitly per context.

**Approved Plan**

- Files to create/modify: retention/status/maintenance contracts, MySQL maintenance adapter, status and purge commands, shared `ErrorSanitizer` interface, expanded `InboxLogger`, provider and command registration, unit/integration tests, `docs/architecture/inbox-operations.md`, documentation indexes, this log and Task004 verification.
- Design: per-context tables resolved from `config/inbox.contexts`; manual purge only; no default retention; purge deletes only complete rows older than the cutoff in oldest-first bounded batches; status reports counts and completion timestamps and marks purgeable records as not evaluated when no retention exists; logs include structured metadata, sanitized errors and latency for processed, duplicate and stale outcomes.
- Planned tests: retention resolution and validation, status snapshot validation, sanitized logging without payloads, real-MySQL purge cutoff/batch/context isolation/status counts and command validation failures.
- Acceptance criteria: `docs/tasks/004-inbox-idempotent-consumers-and-event-ordering.md`.

**Implementation**

- Changes made: added `ErrorSanitizer` and made `OutboxErrorSanitizer` implement it without behavior changes; added `InboxRetention`, `InvalidInboxRetention`, `InboxStatusSnapshot`, `InboxMaintenanceStore` and `MySqlInboxMaintenance`; added `manager:integration-events:inbox:status` and `manager:integration-events:inbox:purge`; expanded `InboxLogger` with stale outcomes, latency, sanitized error messages and structured metadata; logged stale events from the RabbitMQ consumer; injected the sanitizer through `InboxServiceProvider`; registered both commands in `bootstrap/app.php`; added unit and MySQL/RabbitMQ-backed tests; wrote the Inbox operations runbook and updated the documentation index.
- Decisions taken: no retention default; purge is manual and fails closed; `--context` is optional, with all configured contexts processed when omitted; unknown contexts and non-positive/non-numeric retention or limits fail without deleting records; status reports `purgeableRecords = null` when no retention is configured or provided; `oldestProcessedAt` and `newestProcessedAt` cover all completed rows (processed and stale), matching purge eligibility; stale rows are logged separately from processed and duplicate outcomes.
- Payload and security: Inbox rows store metadata only. Logs never include payload contents. Failure messages are sanitized and control characters normalized. Dead-letter diagnostics remain sanitized by `OutboxErrorSanitizer`.
- Discarded changes and reasons: a default retention window was discarded because no duration is approved; automatic cleanup was discarded because purge must be explicit and observable; a shared Inbox table or generic migration builder was discarded because each context owns its schema and migration.
- Scope preserved: no production Inbox table or migration, no business projection, no new dependency, no Event Sourcing, no Redis, no producer-side Outbox change and no legacy User/RabbitMqEventBus change.

**Verification**

- Command: `docker exec inventory-management-app-1 sh -lc 'cd /var/www/html && php vendor/bin/phpunit tests/Unit/Shared/Application/Inbox/InboxRetentionTest.php tests/Unit/Shared/Application/Inbox/InboxStatusSnapshotTest.php tests/Unit/Shared/Infrastructure/Inbox/InboxLoggerTest.php'`
- Result: OK (20 tests, 50 assertions).
- Command: `docker exec inventory-management-app-1 sh -lc 'cd /var/www/html && php vendor/bin/phpunit tests/Integration/Shared/Infrastructure/Inbox/MySqlInboxMaintenanceTest.php tests/Integration/Shared/Infrastructure/Console/Inbox/InboxCommandsTest.php'`
- Result: OK (28 tests, 103 assertions). Covers purge cutoff, committed-only eligibility, oldest-first batch limits, context isolation, status counts, missing/invalid retention, invalid limits and unknown contexts.
- Command: `docker exec inventory-management-app-1 sh -lc 'cd /var/www/html && php vendor/bin/phpunit tests/Unit/Shared/Application/Inbox tests/Unit/Shared/Infrastructure/Inbox tests/Integration/Shared/Application/Inbox'`
- Result: OK (69 tests, 213 assertions).
- Command: `docker exec inventory-management-app-1 sh -lc 'cd /var/www/html && php vendor/bin/phpunit tests/Integration/Shared/Infrastructure/Bus/Event/RabbitMq/RabbitMqIntegrationEventConsumerTest.php'`
- Result: OK (15 tests, 154 assertions), including stale logging and real broker retry/dead-letter behaviour.
- Command: `docker exec inventory-management-app-1 sh -lc 'cd /var/www/html && php vendor/bin/phpunit'`
- Result: OK (574 tests, 1,854 assertions).
- Command: targeted `php vendor/bin/ecs check` over the changed application, infrastructure, provider, bootstrap and test paths.
- Result: no errors.
- Command: `php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`.
- Result: no errors; the PHPStan baseline was not modified.
- Command: `git diff --check`.
- Result: no whitespace errors.
- Environment: Docker app container with MySQL and RabbitMQ services.
- Tests not executed and reasons: none.

**Review Status**

- `Verified` in Task004 means that the automated checks and acceptance criteria were verified on 2026-11-18 and the technical review was approved on 2026-11-19.
- Delivery: committed as `93bb52c feat(inbox): add observability and safe retention tooling` on `feature/stockflow-foundation`; not pushed.
- No push or pull request was created for Phase 4.

**Human Review**

- Can I explain the change without assistance? Approved during the technical review on 2026-11-19.
- What would I change if I had more time? Add dashboard metrics for Inbox growth, retry volume, stale volume and dead-letter volume once a monitoring backend is approved.
- What technical debt remains? No Inbox retention duration is approved, so tables accumulate until an operator decides a window. Strict ordering with multiple workers still requires context-owned per-aggregate serialization. OD-002 remains open.

### 2026-11-11 — Task 003: Transactional Outbox and Integration Infrastructure

**Objective**

- Persist integration events in a shared Outbox table within the same database transaction as the originating business change.
- Publish them asynchronously to RabbitMQ only after positive broker confirmation and successful routing.
- Provide claim fencing, retries, terminal failure handling, operator recovery, status reporting, published-record retention and operational documentation.

**Research**

- Files inspected: `AGENTS.md`, ADR 003, ADR 004, the Task003 specification, `src/Shared/Infrastructure/Bus/Event/RabbitMq`, `src/Shared/Infrastructure/Database`, the existing console commands, `config/queue.php`, `phpunit.xml`, `ecs.php`, `phpstan.neon` and the existing shared test infrastructure.
- Existing behavior: the application already had a legacy `RabbitMqEventBus`, Eloquent domain-event persistence and generated Supervisor consumer files. The Outbox did not exist.
- Reused contracts: `SimpleUuid`, `TransactionalSession`, `ext-amqp`, Laravel's database connection and command registration.
- Verified facts: MySQL supports `SELECT ... FOR UPDATE SKIP LOCKED`; the project uses `ext-amqp` publisher confirms; the default connection is shared with business writes; existing Supervisor files are generated outside version control.
- Hypotheses/risks: a separate Outbox connection would break atomicity, so it was rejected. Forcing a deterministic RabbitMQ confirmation timeout against the real broker is not reliable, so that path is covered at the publication-state level.

**Approved Plan**

- Files to create/modify: Outbox application contracts and value objects, the `outbox` migration, MySQL recorder/repository, envelope serializer, retry policy, confirmed publisher, publisher logger, four console commands, configuration, tests, the operational runbook and documentation indexes.
- Design: one shared `outbox` table with logical ownership through `producer`; business and Outbox writes share the default connection and transaction; one-record claim batches with lease-based token fencing; retries with exponential backoff; terminal `failed` records recoverable only through explicit requeue; published-only purge with configurable retention.
- Planned tests: unit tests for records, statuses, serialization, retry policy, publication outcomes and logging; integration tests for transaction atomicity, concurrency, fencing, real RabbitMQ confirms/routing, retries, terminal failure, requeue, status aggregation and purge.
- Acceptance criteria: `docs/tasks/003-transactional-outbox-and-integration-infrastructure.md`.

**Implementation**

- Changes made: added the shared Outbox table and transactional writer; the claim-fenced MySQL repository; deterministic integration-event envelope; RabbitMQ publisher using persistent delivery, mandatory routing and confirms; retry and terminal-failure handling; requeue; status and purge commands; retention, retry and logging configuration; structured per-record and batch-summary logs; a reusable `OutboxErrorSanitizer` applied before errors are persisted, logged or displayed; `docs/architecture/outbox-operations.md`; documentation indexes and Task003 verification.
- Decisions taken: the Outbox always uses the application's default database connection and does not allow an independent one; retention is configurable with a seven-day default and a one-day minimum; retry limits and backoff are configurable with the previous defaults preserved; logging and batch summaries can be disabled separately; status reports database-backed health only and does not probe the RabbitMQ broker; `failed` records are terminal and excluded from automatic purge.
- Error sanitization: `OutboxErrorSanitizer` is a stateless, pattern-based policy applied at four boundaries: the publisher's error description, logger context, repository writes and reads, and status rendering. It redacts URI/DSN credentials, passwords, secrets, tokens, API keys, authorization headers, JWTs, common provider tokens, PEM private keys and usernames. After redaction it normalizes CR/LF, tabs and other non-printable control characters to single spaces, preventing log forging and keeping operational errors on one logical line. Legacy rows are sanitized on read, and exhaustion recovery rewrites legacy errors in sanitized form. Sanitization is defense in depth, not a guarantee that arbitrary business secrets are detected.
- Payload ownership: this task introduces no producer mapping and therefore adds no integration-event payload contents. Logs and status output never include stored payload values; payload-content sensitivity remains the responsibility of each producing bounded context. Task003 does not claim that future producer-owned payloads are free of sensitive information.
- Discarded changes and reasons: a separate Outbox connection was discarded because it would break atomicity; automatic failed-record deletion was discarded because terminal failures require explicit operator review; broker health probing from the status command was discarded because the broker is external and the command remains a read-only database report; deleting the stale Outbox context document was discarded in favour of rewriting it as a final-state checkpoint.
- Scope preserved: no Inventory-specific event mapping, Inbox, projection, Saga, Event Sourcing or legacy User/RabbitMqEventBus behaviour change was introduced. OD-002 and OD-003 remain open.

**Verification**

- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Unit/Shared/Application/Outbox tests/Unit/Shared/Infrastructure/Outbox`
- Result: OK (137 tests, 304 assertions). Includes the sanitizer pattern, CR/LF, tab, C0/C1, U+2028/U+2029, invalid UTF-8, idempotency and secret-redaction cases.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Shared/Infrastructure/Outbox/MySqlOutboxRepositoryTest.php tests/Integration/Shared/Infrastructure/Console/Outbox/OutboxCommandsTest.php`
- Result: OK (41 tests, 349 assertions). Covers sanitized retry/terminal errors, legacy exhaustion errors, legacy status errors and command output redaction.
- Command: `docker compose exec -T app php vendor/bin/phpunit tests/Integration/Shared/Infrastructure/Outbox/OutboxPublisherTest.php`
- Result: OK (7 tests, 97 assertions).
- Command: the complete Outbox unit and integration suites with `--order-by=random`.
- Result: OK (197 tests, 813 assertions), random seed 1794397318.
- Command: the real-broker negatively acknowledged publication test, executed three times.
- Result: 3/3 runs OK (1 test, 5 assertions each).
- Command: `docker compose exec -T app php vendor/bin/phpunit`
- Result: OK (397 tests, 1202 assertions).
- Command: `docker compose exec -T app php vendor/bin/ecs check` over the changed Outbox, command, configuration, provider and test files.
- Result: no errors.
- Command: full-project `docker compose exec -T app php vendor/bin/ecs check`.
- Result: 46 pre-existing legacy findings in untouched files, including generated `bootstrap/cache` content; none of the changed files are reported. Those legacy findings were not modified.
- Command: `docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Result: no errors; the PHPStan baseline was not modified and no new baseline entries were added.
- Command: `git diff --check`.
- Result: no whitespace errors.
- Environment: Docker app container with MySQL and RabbitMQ services.
- Tests not executed and reasons: there is no deterministic real-broker confirmation-timeout test. The timeout path is covered by publication-state tests, while real-broker tests cover positive confirmation, unroutable returns and negative acknowledgements.

**Review Status**

- `Verified` in Task003 means that the automated checks and acceptance criteria were verified and the technical review was approved on 2026-11-12.
- The review findings were resolved before this verification: secrets are sanitized before persistence, logging and status display; control characters are normalized to prevent log forging; the stale Outbox context document was rewritten; the payload-sensitivity criterion now separates infrastructure and producer responsibilities; and the technical review was approved after the verification.
- Delivery: committed as `c55984d feat(outbox): add operations tooling and sanitize publication errors` and pushed to `origin/feature/stockflow-foundation`.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add a consumer-side Inbox and a deterministic broker-timeout harness when the required infrastructure exists.
- What technical debt remains? Consumer idempotency and Inbox retention belong to Task004; Inventory event mapping belongs to Task006; aggregate versioning and event ordering (OD-002) remain open. The sanitizer is pattern-based and cannot detect arbitrary business secrets.

### 2026-11-09 — Task 001: Inventory Domain and Application Foundation

**Objective**

Implement the initial Inventory bounded context foundation, establishing the domain model and application use cases required to manage stock and reservations. The implementation must preserve domain independence from Laravel, Eloquent, HTTP, messaging infrastructure and other external technologies.

**Research**

- Confirmed that the Inventory bounded context did not exist before this task.
- Reviewed the existing shared Domain building blocks, including UUID value objects, integer value objects, aggregate roots, domain events, domain errors and command abstractions.
- Established that `ProductId` would be treated as an opaque UUID because the Catalog context was not part of this task.
- Confirmed that persistence, API endpoints, RabbitMQ integration, Outbox infrastructure and cross-context coordination were outside the scope of this task.

**Approved Plan**

- Create the Inventory bounded context using the repository's modular architecture.
- Implement `StockItem` as the aggregate root, with one stock item per `ProductId`.
- Implement `StockReservation` as an entity owned by `StockItem`.
- Introduce typed UUID identifiers for Inventory concepts.
- Implement `Quantity` as a value object, enforcing non-negative values and positive quantities for stock operations.
- Define the `StockItemRepository` contract in the Domain layer.
- Implement the application use cases for initial stock creation, adding stock, reserving stock and releasing reservations.
- Record domain events for the relevant stock and reservation state changes.
- Add unit tests for the domain model and application use cases.
- Keep the implementation independent of persistence and external infrastructure.

**Implementation Summary**

- Created the Inventory Domain and Application structure.
- Implemented the `StockItem` aggregate root and its stock-management invariants.
- Implemented `StockReservation` as an entity owned by `StockItem`.
- Added typed identifiers for stock items, products, reservations and orders.
- Added the `Quantity` value object.
- Defined the `StockItemRepository` Domain contract.
- Implemented the application use cases for initial stock creation, adding stock, reserving stock and releasing reservations.
- Added the corresponding domain events and domain exceptions.
- Added unit tests covering the aggregate, reservation lifecycle, domain invariants and application handlers.
- Kept persistence, API, RabbitMQ, Outbox and Orders integration outside the implementation.

**Design Decisions**

- A `StockItem` represents the stock of one `ProductId`.
- Each `StockItem` owns its reservations; reservations are not independent aggregates.
- `ProductId` is an opaque UUID in Inventory. The Inventory context does not depend on Catalog to validate product existence.
- Available stock is calculated as on-hand stock minus reserved stock.
- The aggregate maintains the invariant that reserved stock cannot exceed on-hand stock.
- Active reservation quantities must reconcile with the aggregate's reserved quantity.
- Released reservations cannot be released again.
- The repository contract belongs to the Domain layer because it represents the collection and lifecycle of the aggregate.
- The implementation contains no persistence adapter, HTTP interface, RabbitMQ integration or cross-context transaction coordination.

**Discarded Approaches**

- Treating `StockReservation` as an independent aggregate.
- Making Inventory depend on the Catalog context to validate `ProductId`.
- Introducing persistence or messaging infrastructure into the Inventory Domain foundation.
- Introducing warehouse or location management in this initial implementation.

**Verification**

- Command: `php vendor/bin/phpunit` inside the app container
- Result: 197 tests, 374 assertions
- Command: `php vendor/bin/ecs check` and `php vendor/bin/phpstan analyse`.
- Result: ECS and PHPStan report no errors in the changed code.
- Environment: Docker app container with MySQL and RabbitMQ services.
- Tests not executed: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Pending human review.
- What technical debt remains? Persistence, API endpoints, Outbox, Inbox, integration-event publishing and cross-context coordination remain outside the scope of this task and are addressed by subsequent tasks.

### 2026-11-07 — Task 02: Shared Domain Event UUID Compatibility and Test Structure

**Objective**

- Use UUID aggregate identifiers in shared domain events while keeping event identity independent.
- Establish reliable Unit, Integration and Api PHPUnit suites without changing the User model's internal identity.

**Research**

- Files inspected: `src/Shared/Domain/Bus/Event/DomainEvent.php`, `src/Shared/Domain/ValueObject/Uuid.php`, `src/Shared/Infrastructure/Bus/Event/DomainEventJsonSerializer.php`, `src/Shared/Infrastructure/Bus/Event/DomainEventJsonDeserializer.php`, `src/Api/User/Domain/UserCreatedDomainEvent.php`, `src/Shared/Infrastructure/Bus/Event/MySql/MySqlEloquentDomainEventsConsumer.php`, shared test support, `phpunit.xml` and `docs/tasks/002-shared-domain-event-compatibility-and-test-structure.md`.
- Existing behavior: `DomainEvent` used an integer aggregate identifier, while `eventId` was already an independent UUID. The `domain_events.aggregate_id` column was already a UUID. PHPUnit only declared the `api` suite.
- Reused contracts: `SimpleUuid`/`Uuid` for UUID validation, `DomainEventMapping` for event resolution, and existing event mothers and comparators.
- Verified facts: the project had not been installed or executed before this work, so there were no historical `domain_events` rows to preserve. The schema already accepted UUID aggregate identifiers.
- Hypotheses/risks: legacy numeric identifiers cannot be converted safely or assigned invented UUIDs. They must fail explicitly.

**Approved Plan**

- Files to create/modify: shared domain event contract, the existing User event and model, event mother, serialization/deserialization and consumer regression tests, `phpunit.xml` and this implementation log.
- Design: UUID string aggregate identifiers validated at the event boundary; `eventId` remains independent; no schema change or historical backfill; the deserializer rejects non-string or non-UUID aggregate identifiers explicitly.
- Planned tests: event identity, serialization/deserialization round trips, MySQL and RabbitMQ consumer regression, and legacy numeric identifier rejection.
- Acceptance criteria: `docs/tasks/002-shared-domain-event-compatibility-and-test-structure.md`.

**Implementation**

- Changes made: `DomainEvent` now accepts and validates UUID strings for `aggregateId`; `UserCreatedDomainEvent` uses the User UUID as its aggregate identifier and no longer receives the internal numeric ID; `User::pushDomainEvent()` publishes the User UUID; serialization keeps event and aggregate identities separate; PHPUnit declares `unit`, `integration` and `api` suites; shared infrastructure tests moved to `tests/Unit` and `tests/Integration`; MySQL and RabbitMQ tests assert UUID preservation; MySQL consumer tests cover deletion after successful consumption, partial consumption and preservation on subscriber failure.
- Decisions taken: no numeric-to-UUID conversion, no invented UUID values, no historical backfill and no schema change. `DomainEventJsonDeserializer` validates that `data.attributes.id` is a string and a valid UUID before reconstructing the event.
- Historical compatibility policy: this project had not been executed before this task and has no historical domain events to preserve. Unsupported aggregate identifiers fail explicitly instead of being converted.
- Discarded changes and reasons: historical backfill or dual-read compatibility was discarded because there are no historical events and it would add unsupported behavior.

**Verification**

- Command: `php vendor/bin/phpunit` inside the app container.
- Result: 41 tests, 78 assertions.
- Command: `php vendor/bin/ecs check` and `php vendor/bin/phpstan analyse`.
- Result: ECS and PHPStan report no errors in the changed code.
- Environment: Docker app container with MySQL and RabbitMQ services.
- Tests not executed and reasons: none.

**Human Review**

- Can I explain the change without assistance? Pending human review.
- What would I change if I had more time? Add malformed-envelope coverage for the event identifier and occurrence timestamp.
- What technical debt remains? Outbox, Inbox, integration-event envelopes and projections remain out of scope. The User event password payload should be reviewed separately.

