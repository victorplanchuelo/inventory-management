# Open Decisions Register

This document tracks unresolved architectural and technical decisions that may affect future StockFlow implementation tasks.

Its purpose is to prevent decisions, risks and dependencies identified during research or implementation from being lost between tasks or conversations.

This register complements the Architecture Decision Records (ADRs). It does not replace them.

## 1. Status

Each entry must use one of the following statuses:

- **Open:** the decision has been identified but has not been evaluated or resolved.
- **Under Review:** the decision is being actively evaluated as part of a task.
- **Decided:** the decision has been resolved and its outcome has been documented in the relevant architecture document or ADR.
- **Deferred:** the decision has deliberately been postponed, with a reason and a future review trigger.

A decision must not be marked as Decided merely because a preferred option has been discussed. The outcome must be explicitly agreed and documented.

## 2. Open Decisions

### OD-001 — Atomicity of Order Confirmation Across Bounded Contexts

**Status:** Decided

**Context:**

The initial transaction model described in ADR 002 was revised to preserve bounded-context ownership.

The current architecture establishes that:

- Orders owns Order persistence and its business lifecycle.
- Inventory owns StockItem persistence, reservations and its own Outbox.
- Inventory reservation is atomic within an Inventory-owned transaction.
- Orders confirmation and its Outbox records belong to an Orders-owned transaction.
- Neither context should access or modify the other's internal persistence.

The business requirement remains that an order must never be confirmed unless all required stock has been successfully reserved.

Task007 implemented the Orders lifecycle, creation, retrieval and cancellation without implementing confirmation or Inventory reservation coordination.

**Original decision questions (resolved by ADR 006):**

Determine how order confirmation can guarantee that an order is not confirmed without all required stock being reserved, without silently introducing cross-context persistence coupling or assuming a distributed transaction.

Alternatives to evaluate include synchronous reservation with compensation, a pending-confirmation workflow, and any explicitly justified shared-transaction approach.

**Resolution:**

ADR 006 decides the protocol for guest checkout: synchronous atomic reservation through Inventory's application boundary, Stripe payment started only after reservation, confirmation only after verified capture with a still-valid reservation, and explicit compensation (idempotent release, full refund) plus durable recovery sweeps. No transaction spans contexts. See `docs/adr/006-guest-checkout-and-cross-context-coordination.md` and `docs/architecture/guest-checkout-and-payments.md`.

**Related documents:**

- `docs/adr/002-atomic-stock-reservation.md`
- `docs/adr/006-guest-checkout-and-cross-context-coordination.md`
- `docs/architecture/architectural-reference.md`
- `docs/project/requirements.md`

**Resolution trigger:**

Resolved by ADR 006 before Task008 implementation planning.

---

### OD-002 — Aggregate Versioning and Event Ordering Guarantees

**Status:** Open

**Context:**

Consumers and projections may need aggregate versions to identify stale, duplicated or out-of-order integration events.

The event infrastructure must not assume that RabbitMQ delivery ordering alone guarantees correct projection state.

Task006 publishes Inventory integration events without `aggregateVersion`. The absence is intentional and documented in `docs/architecture/inventory-integration-events.md`; this decision remains open for any future version-based ordering or projection correctness.

Task005 Phase 2 orders the Orders availability projection with a strict `sourceOccurredAt` watermark instead of inventing an aggregate version. Equal timestamps are treated as stale, so two distinct events with the same second-precision timestamp cannot be ordered reliably. That limitation keeps OD-002 open.

Task008 (ADR 006) introduces no aggregate versions: its new consumers rely on state machines, row locks and idempotent processing records. That assessment does not resolve this decision.

**Decision required:**

Define:

- Whether aggregate versions are required.
- Which component owns version generation.
- How versions are incremented and persisted.
- Whether version changes must be committed atomically with business state and Outbox records.
- How consumers detect missing versions and recover safely.

**Related documents:**

- `docs/tasks/003-transactional-outbox-and-integration-infrastructure.md`
- `docs/tasks/004-inbox-idempotent-consumers-and-event-ordering.md`
- `docs/tasks/005-orders-inventory-availability-projection.md`
- `docs/adr/003-outbox-rabbitmq.md`
- `docs/adr/004-integration-events-and-cross-context-communication.md`

**Resolution trigger:**

Before relying on aggregate versions for event publication or projection correctness.

---

### OD-003 — Inventory Domain Events to Integration Event Mapping

**Status:** Decided

**Context:**

Inventory domain events represent internal business facts. Integration events are external contracts intended for communication between bounded contexts.

The exact mapping and contract have not yet been fully defined.

**Decision required:**

Determine:

- Which Inventory domain events require external publication.
- Whether initial stock registration, stock addition, reservation and release require separate integration events.
- Exact event names and payloads.
- Event contract versioning.
- Which resulting stock quantities and identifiers must be included.
- How integration contracts remain independent of internal domain classes.

**Resolution:**

Task006 defined and implemented the Inventory integration-event catalogue documented in `docs/architecture/inventory-integration-events.md` and mapped by `StockItemIntegrationEventMapper`.

- Producer: `inventory`.
- Aggregate type: `stock_item`.
- Contract version: `1`.
- Published events: `inventory.stock_registered`, `inventory.stock_added`, `inventory.stock_reserved` and `inventory.stock_released`.
- Payloads contain the resulting committed `onHand`, `reserved` and `available` values plus the operation-specific identifiers and quantities.
- Each mapped Inventory domain event produces one integration event. Domain events remain internal and do not become public contracts automatically.
- Inventory publishes without `aggregateVersion`; OD-002 remains open.

**Related documents:**

- `docs/architecture/inventory-integration-events.md`
- `docs/tasks/003-transactional-outbox-and-integration-infrastructure.md`
- `docs/tasks/006-inventory-persistence-and-stock-reservation.md`
- `docs/adr/003-outbox-rabbitmq.md`
- `docs/adr/004-integration-events-and-cross-context-communication.md`

**Resolution trigger:**

Resolved by Task006 when the Inventory integration-event catalogue was implemented and documented.

---

### OD-004 — Projection Initialization and Reconciliation

**Status:** Decided

**Context:**

Cross-context projections are eventually consistent and need a reliable initial state.

Processing only events published after a consumer starts may leave a projection incomplete.

**Decision required:**

Define:

- How a projection is initialized from existing source data.
- How initialization is coordinated with event consumption.
- How missed events or gaps are detected.
- How projections are reconciled with their source context.
- Whether a controlled snapshot or synchronization mechanism is required.

**Resolution:**

Task005 Phase 3 establishes a controlled snapshot export/import procedure with an Inventory reconciliation fence, documented in [orders-inventory-availability-projection.md](orders-inventory-availability-projection.md):

- Inventory owns snapshot export (`manager:inventory:stock-snapshot:export`). The export takes an exclusive lock on the single `inventory_stock_mutation_fence` row, reads `inventory_stock_items`, computes a `generatedAt` watermark strictly later than every included row `updated_at`, sets `fence_until = generatedAt + 1 second`, holds the fence until that instant, and writes a versioned JSON snapshot atomically via a temporary file and rename.
- Every Inventory stock mutation enters through `StockItemTransaction` and acquires a shared lock on the fence row. Mutations wait while `fence_until` is in the future, so events constructed before the export are included in the snapshot and events constructed after the export are strictly newer than `generatedAt`.
- Orders owns snapshot import (`manager:orders:inventory-availability:import`). The import validates the JSON envelope, every row, each row `sourceOccurredAt < generatedAt`, and duplicate `productId` values before applying all rows in one `TransactionalSession` transaction through `InventoryAvailabilityRepository::apply()` with `generatedAt` as the projection watermark. It does not access Inventory tables or classes.
- The fence removes the equal-second ambiguity between a snapshot and a live event: a snapshot can repair an event and a newer Inventory state that share the same second, while an old snapshot cannot overwrite a newer event. Initialization and reconciliation do not depend on permanent Outbox history and do not require stopping the live consumer.
- Inventory stock writes pause for roughly one to two seconds per export. Run exports during low traffic. All Inventory stock write paths must continue to use `StockItemTransaction`.
- OD-002 remains open. The fence orders snapshot state against live events; it does not order two distinct live events with the same `occurredAt`.

**Related documents:**

- `docs/architecture/orders-inventory-availability-projection.md`
- `docs/tasks/004-inbox-idempotent-consumers-and-event-ordering.md`
- `docs/tasks/005-orders-inventory-availability-projection.md`
- `docs/project/requirements.md`

**Resolution trigger:**

Decided by the approved Inventory reconciliation fence in Task005 Phase 3. Implementation remains subject to technical review before Task005 is marked `Verified`.

---

### OD-005 — Initial Catalog Scope

**Status:** Deferred

**Context:**

Orders and Inventory use ProductId as an external UUID reference. Neither context owns product descriptive information.

Task008 assigns Orders ownership of seeded `product_prices` (commercial unit prices in minor units) for the MVP without creating a Catalog aggregate or product descriptive ownership. Catalog scope itself remains deferred below.

Catalog is desirable, but it is not required for the initial Inventory foundation.

**Decision required:**

Determine whether Catalog belongs in the initial delivery scope or should be implemented later.

If deferred, define how ProductIds are supplied and managed during the period in which Catalog does not exist.

**Related documents:**

- `docs/project/requirements.md`
- `docs/architecture/domain-model.md`

**Review trigger:**

Before defining or implementing the Catalog foundation, or when product creation and lifecycle requirements become necessary.

---

### OD-006 — Reservation Request Idempotency

**Status:** Decided

**Context:**

Task006 delivered atomic single-product and multi-product reservations. The application commands generate reservation identifiers internally and do not accept a caller-supplied request identity.

Inventory guarantees that each reservation identifier is applied at most once. It cannot identify two separate requests as the same business intent. A caller that retries after an ambiguous failure, such as a timeout after the Inventory transaction committed, can therefore create a second reservation.

Task007 does not call Inventory reservations and introduces no retry policy.

**Original decision questions (resolved by ADR 006):**

Define the identity and retry semantics of a reservation request before Orders confirmation relies on Inventory reservations. At minimum:

- Whether the caller supplies an idempotency key or a reservation-request identifier.
- How Inventory persists and enforces that identity.
- What response is returned for a duplicate request.
- How retries interact with multi-product batches.

**Resolution:**

ADR 006 decides: the caller supplies a `reservationRequestId` and deterministic per-line reservation identifiers; Inventory persists the identity, a parameter fingerprint and the original outcome atomically; replay with the same parameters returns the original result, reuse with different parameters conflicts, all insufficient lines are reported together, and release is idempotent (already-released succeeds). See `docs/adr/006-guest-checkout-and-cross-context-coordination.md`.

**Related documents:**

- `docs/tasks/006-inventory-persistence-and-stock-reservation.md`
- `docs/adr/002-atomic-stock-reservation.md`
- `docs/adr/004-integration-events-and-cross-context-communication.md`
- `docs/adr/006-guest-checkout-and-cross-context-coordination.md`
- OD-001 in this register

**Resolution trigger:**

Resolved by ADR 006 before Task008 implementation planning.

## 3. Review Process

The register must be reviewed at the beginning of every task's Research phase.

For each entry:

1. Determine whether it affects the task being researched.
2. If it does, decide whether it must be resolved before the task plan can be approved.
3. If it must be resolved, evaluate the alternatives and document the agreed outcome.
4. If it does not need to be resolved yet, leave it Open or explicitly mark it Deferred with a review trigger.
5. When a decision is approved, update the relevant architecture document or create/update an ADR.
6. Mark the entry Decided only after the decision has been documented.

A task plan must identify any relevant unresolved decisions and explain whether they block implementation.

## 4. Maintenance Rules

- Assign a stable identifier to every new decision.
- Do not delete resolved entries; retain them as historical records.
- Link each entry to the relevant task, requirement, architecture document or ADR.
- Do not duplicate complete ADR content in this register.
- Do not record already settled decisions as open.
- Add newly discovered architectural conflicts or significant technical decisions during Research and Review.
- Update the register whenever a decision is resolved, deferred or materially changed.

The register is a living project document and must remain synchronized with the actual implementation and approved architecture.
