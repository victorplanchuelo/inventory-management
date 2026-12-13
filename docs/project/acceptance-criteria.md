# Acceptance Criteria — StockFlow

The following criteria describe observable outcomes. They should be converted into automated tests wherever possible.

## Orders and Reservations

### AC-01 — Order with Sufficient Stock

**Given** that all products have sufficient available stock  
**When** an order is created with those line items and its checkout completes with a verified captured payment  
**Then** the order is confirmed and one reservation is recorded for each line item.

### AC-02 — Insufficient Stock for One Line Item

**Given** that one order line item requests more units than are available  
**When** the order creation/confirmation is attempted  
**Then** the operation fails with a clear business error, the order is not confirmed, and no partial reservation is persisted.

> **Superseded in part by Task008:** the failure must report **every** unavailable product, and no payment is started.

### AC-03 — Empty Order

**When** an order is created without line items  
**Then** the domain rejects the operation.

### AC-04 — Invalid Quantity

**When** a line item has a zero or negative quantity  
**Then** it is rejected before any changes are persisted.

### AC-05 — Valid Cancellation

**Given** a cancellable order with active reservations  
**When** the order is cancelled  
**Then** the order transitions to the cancelled state and the reservations are released exactly once.

> **Superseded in part by Task008:** this now also applies to `Confirmed` orders (coordinated release and, when paid, a full refund); Task007's 409 rejection of confirmed cancellation is superseded. Original wording above retained for traceability.

### AC-06 — Repeated Cancellation

**Given** an order that has already been cancelled  
**When** cancellation is requested again  
**Then** the behavior follows the domain's explicit policy and never duplicates the stock release.

> **Superseded in part by Task008:** Task007 defined the repeated-cancellation policy; Task008 additionally exercises and guarantees stock-release deduplication through idempotent release and refund keys. Original wording above retained for traceability.

## Concurrency and Persistence

### AC-07 — Two Orders Competing for the Last Available Units

**Given** that the available stock is insufficient to cover both orders  
**When** both attempt to reserve stock concurrently  
**Then** only reservations that fit within the available stock are committed, and inventory never becomes negative.

### AC-08 — Deterministic Lock Ordering

Line items/products are locked in a stable order to reduce the risk of deadlocks.

### AC-09 — Rollback

If any write within the transactional operation fails, the order, line items, reservations, stock changes and associated Outbox messages are rolled back.

## Outbox and RabbitMQ

### AC-10 — Atomic Outbox Recording

The business change and its Outbox message are committed or rolled back together.

### AC-11 — RabbitMQ Unavailable

If RabbitMQ is unavailable after the commit, the confirmed order and Outbox message remain persisted for a subsequent retry.

### AC-12 — Duplicate Delivery

**Given** that a consumer has successfully processed an integration message  
**When** the same message is delivered again with the same `eventId`  
**Then** the consumer recognizes the duplicate and does not repeat its business effect or projection update.

### AC-13 — Consumer Failure

Transient errors are retried according to the configuration.

Permanent failures are isolated and observable through a dead-letter queue or an equivalent mechanism.

A failed processing transaction must not leave a processed-message record or partial local changes.

### AC-14 — Stable Message Identity

**Given** an Outbox message that has failed publication  
**When** the publisher retries it  
**Then** the message retains the same `eventId` and event contract identity.

## Integration Events and Inbox

### AC-15 — Context-Owned Integration Contracts

**Given** that a bounded context publishes an integration event  
**When** another context consumes it  
**Then** the consumer uses the published contract and does not depend on the producer's internal domain classes or persistence models.

### AC-16 — Independent Consumer Processing

**Given** that multiple bounded contexts consume the same integration event  
**When** each consumer processes it  
**Then** each context maintains its own processing state and local effects independently.

### AC-17 — Atomic Inbox and Local Update

**Given** an integration message that updates a local projection  
**When** the consumer processes the message  
**Then** the processed-message record and projection update are committed together.

If either operation fails, neither change remains committed.

### AC-18 — Out-of-Order Messages

**Given** that a consumer receives an event whose aggregate version is older than the version already applied  
**When** the consumer processes it  
**Then** the configured version policy prevents stale data from overwriting newer projection state.

### AC-19 — Missing Aggregate Version

**Given** that a consumer receives an event with a missing or unexpected aggregate version  
**When** version ordering is required by that projection  
**Then** the consumer follows its documented policy, such as deferring processing or initiating reconciliation, rather than silently assuming the event is safe to apply.

## Projections and Queries

### AC-20 — Projection Updated from Integration Event

**Given** that a context consumes a supported integration event  
**When** the message is successfully processed  
**Then** its own projection is updated with the relevant information.

### AC-21 — Projection Ownership

**Given** that a context requires information owned by another context  
**When** it maintains a local projection  
**Then** it updates that projection through integration events or an explicitly documented synchronization mechanism, without directly querying or modifying the source context's internal tables.

### AC-22 — Projection-Based API Query

**Given** that a context exposes a query backed by one of its projections  
**When** the API request is received  
**Then** the Application query uses a context-owned query interface and returns the documented response structure.

The controller must not access projection tables directly.

### AC-23 — Eventual Consistency

**Given** that a source context commits a business change and publishes an integration event  
**When** a consuming context has not processed that event yet  
**Then** its projection may temporarily show the previous state.

The system must not represent the projection as guaranteed to be immediately up to date.

### AC-24 — Stale Inventory Projection

**Given** that Orders has an inventory projection that reports sufficient available stock  
**When** an order is confirmed  
**Then** the confirmation use case checks and reserves stock against Inventory's authoritative state.

A stale projection must never cause an invalid reservation or allow stock to become negative.

### AC-25 — Projection Initialization and Reconciliation

**Given** that a projection must be initialized or reconciled  
**When** its documented synchronization strategy is executed  
**Then** the projection can be brought into a consistent state with its source without accessing the source context's internal persistence directly.

The exact synchronization mechanism must be defined by the projection specification.

## Catalog and Product References

### AC-26 — Product Reference Without Catalog

**Given** that Catalog has not yet been implemented  
**When** Orders or Inventory references a product  
**Then** it uses `ProductId` as an external reference without creating a duplicate Product aggregate.

### AC-27 — Catalog Product Projection

**Given** that Catalog is implemented and publishes a supported product integration event  
**When** Orders consumes that event  
**Then** its product projection is updated without modifying Catalog's product data.

This criterion applies when Catalog is included in the implementation scope.

## Quality and API

### AC-28 — Independent Domain

Domain unit tests run without starting Laravel, MySQL or RabbitMQ.

### AC-29 — HTTP Contract

Routes return documented status codes and response structures, and validate incoming data.

### AC-30 — Automated Quality

CI runs tests, static analysis and the code style checks configured in the repository.

### AC-31 — Reproducible Setup

Anyone who clones the project can start its dependencies, configure the environment, run migrations and execute tests by following the documentation.

## Guest Checkout, Payments and Expirations (Task008)

### AC-32 — Single Active Attempt and Snapshot

**Given** an order with an active checkout attempt  
**When** a second attempt or a line change is requested  
**Then** it is rejected; the attempt operates only on its immutable snapshot, copied from the order's snapshot at attempt creation without repricing.

### AC-33 — Reservation Request Replay

**Given** a reservation request already processed by Inventory  
**When** the same request identity is repeated with the same parameters  
**Then** the original outcome and reservation identifiers are returned without new reservations; the same identity with different parameters is a conflict.

### AC-34 — Verified Capture Required

**Given** a browser redirect or an apparently successful synchronous response  
**When** capture has not been verified from authoritative provider state  
**Then** the order is not confirmed.

### AC-35 — Fifteen-Minute Expiry Races

**Given** the attempt deadline elapses  
**When** Stripe confirms expiry, confirms completion, or the outcome is unknown  
**Then** respectively the reservation is released, the capture is processed (refunded if the reservation is no longer valid), or the payment enters progressive reconciliation without a blind second charge.

### AC-36 — Unknown Payment and Order Expiry

**Given** a payment of unknown outcome at the 24-hour order-inactivity expiry  
**When** the order expires  
**Then** the order becomes `Cancelled` but the financial case remains open; a later-confirmed capture is refunded in full, and after 24 hours unknown the case is in operational review without being auto-failed.

### AC-37 — Refund Uniqueness

**Given** a refund already created for a payment  
**When** refund processing is retried or the cancellation is repeated  
**Then** no second refund is created, and the money counts as returned only on provider confirmation.

### AC-38 — Notifications and Secure Access

Durable notification intents are delivered at-least-once across retries and downtime (a duplicate is possible only in the SMTP-to-`Sent` crash window, never claimed as exactly-once); the confirmation e-mail contains the documented order content and secure link; the link works only with a valid, unexpired, unrevoked token — never with the order identifier alone — and raw tokens appear in no logs or events.

### AC-39 — Line Replacement vs Checkout-Start Serialization (proposed with the line contract)

**Given** a `Pending` order that is eligible for both a line replacement and a checkout start  
**When** the two operations are attempted concurrently from independent database connections  
**Then** they serialize on the same order-row lock and re-evaluate eligibility under that lock: either the replacement commits first and the checkout snapshot contains the replaced lines, or checkout commits first and the replacement is rejected with `409 active_checkout_attempt`. Real MySQL lock contention is observed in both orderings, a pre-lock eligibility read never authorizes the operation, and no partial line, snapshot or attempt state remains.

### AC-40 — Commercial Snapshot Capture and Copy (proposed with the Task008 snapshot policy)

**Given** an order whose lines were created or replaced under the commercial snapshot policy
**When** a checkout attempt is created
**Then** the attempt copies lines, unit prices, currency, line totals, total and line revision without reading `product_prices` or repricing; the copy is validated before commit for equality with the order snapshot and for arithmetic consistency (`lineTotal = quantity × unitPrice`, `orderTotal = Σ lineTotal`, one currency across lines and total), and checkout is rejected before calling Inventory if the snapshot is missing or inconsistent; no automatic backfill from current prices occurs.

## Acceptance Criteria Notes

- Criteria involving Catalog apply only when Catalog is included in the approved implementation scope.
- Projection-backed queries are eventually consistent.
- Inventory projections are advisory and must never replace authoritative stock validation.
- Aggregate version checks apply where the producer contract guarantees aggregate version generation.
- Projection initialization and reconciliation mechanisms must be specified before their implementation.
- The exact API response formats, HTTP status codes and error structures must be documented separately.
- These criteria describe observable behavior and do not prescribe unnecessary implementation details.
