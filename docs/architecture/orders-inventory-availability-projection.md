# Orders Inventory Availability Projection

## 1. Purpose and ownership

The Orders bounded context owns a local read model of the current Inventory availability for each product. Orders exposes it through an advisory query API without reading Inventory tables, repositories or models.

The projection is eventually consistent. It stores only Inventory data received through the public integration events defined in [inventory-integration-events.md](inventory-integration-events.md) and through the controlled Inventory snapshot export and Orders import procedure.

Inventory remains the source of truth for stock quantities. Orders must never treat the projection as authoritative for stock mutations.

## 2. Projection model

Table: `orders_inventory_availability`.

| Column | Type | Description |
|---|---|---|
| `product_id` | UUID primary key | Product identifier. One projection row per product. |
| `stock_item_id` | UUID, non-unique index | Inventory stock item the row was derived from. |
| `on_hand` | unsigned bigint | Total stock on hand. |
| `reserved` | unsigned bigint | Reserved stock. |
| `source_occurred_at` | datetime | UTC watermark of the applied Inventory state. |
| `updated_at` | datetime | UTC local projection update time. |

Rules:

- `available` is derived as `on_hand - reserved`; it is not persisted.
- `stock_item_id` is a non-unique index. `product_id` is the only unique key.
- The table has no `aggregate_version`. Inventory publishes no aggregate version and Orders does not invent one.
- Database checks enforce `on_hand >= 0`, `reserved >= 0` and `reserved <= on_hand`.
- The model assumes one stock item per product. If Inventory supports multiple stock items per product, this contract must be reviewed.
- All timestamps are stored as UTC wall-clock values in `DATETIME` columns, avoiding MySQL session-timezone conversions.

The domain object is `Manager\Orders\Domain\InventoryAvailability\InventoryAvailability`. It validates identifiers and quantities, derives `available()` and normalizes timestamps to UTC.

## 3. Event consumption

`InventoryStockProjectionSubscriber` consumes the following public Inventory events with contract version `1`:

| Event | Applied state |
|---|---|
| `inventory.stock_registered` | Resulting `onHand`, `reserved` and `available`. |
| `inventory.stock_added` | Resulting `onHand`, `reserved` and `available`. |
| `inventory.stock_reserved` | Resulting `onHand`, `reserved` and `available`. |
| `inventory.stock_released` | Resulting `onHand`, `reserved` and `available`. |

Consumer identity: `orders.inventory_availability_projection`.

The subscriber validates the envelope and payload before writing:

- `aggregateType` must be `stock_item`.
- `aggregateId` must equal `payload.stockItemId`.
- `stockItemId` and `productId` must be valid UUIDs.
- `onHand`, `reserved` and `available` must be integers.
- `onHand >= 0`, `reserved >= 0` and `reserved <= onHand`.
- `available` must equal `onHand - reserved`. The value is validated but not stored.

Operation-specific fields remain part of the published contract but are not required by this projection. Unknown payload fields are ignored for forward compatibility. Validation failures throw `InvalidInventoryStockEvent`, a permanent failure that is dead-lettered without retries.

Each event is processed inside the shared Inbox transaction. The projection write and the Inbox claim commit or roll back together. The repository requires an active transaction and never starts, commits or rolls back one itself.

Malformed payloads throw `InvalidInventoryStockEvent`, a permanent failure that rolls back the Inbox claim and is dead-lettered without retries. Unsupported event names and versions are rejected by the shared Task04 envelope validation and follow the same permanent-failure path. A projection write failure rolls back both the projection row and the Inbox claim and remains retryable.

## 4. Ordering and concurrency policy

Orders uses `NoOrderingAggregateVersionPolicy` because Inventory publishes no `aggregateVersion`. Duplicate suppression relies on the Inbox unique `(consumer, event_id)` index.

The projection applies a strict `sourceOccurredAt` watermark:

- An event is applied only when its `sourceOccurredAt` is strictly newer than the stored `source_occurred_at`.
- Equal timestamps are stale and leave the row unchanged.
- Values are compared as UTC wall-clock timestamps at second precision.
- The comparison and the conditional assignments execute atomically in one `INSERT ... ON DUPLICATE KEY UPDATE` statement using a MySQL row alias.
- `source_occurred_at` is assigned last so every other conditional assignment compares against the previous watermark.
- The affected-row count decides the outcome: `1` or `2` means `APPLIED`; `0` means `STALE`. This relies on `PDO::MYSQL_ATTR_FOUND_ROWS` staying disabled, which is the connection default and is covered by the repository tests.

Concurrency guarantees:

- A first insert is always `APPLIED`.
- Two first inserts for the same product serialize on the primary key. The loser resolves through the duplicate-key path, compares the committed watermark and returns `APPLIED` or `STALE` without creating a second row.
- A concurrent update waits on the InnoDB row lock. After the winner commits, the waiting transaction evaluates the latest committed watermark and either applies or returns `STALE`.
- A stale outcome still commits the Inbox record as `processed`, because the event itself was handled successfully. The subscriber logs `orders.inventory_availability.projection.stale` with `event_id`, `product_id` and `source_occurred_at`; the event is not retried or dead-lettered.
- Tests verify that two concurrent first events on the same product do not deadlock and leave exactly one row.

The projection does not claim aggregate-version ordering. If Inventory later publishes an aggregate version, a new migration and an explicit contract change are required. OD-002 remains open.

Limitation: because Inventory timestamps have second precision, two distinct events for the same product with the same `occurredAt` are ordered only by the strict-watermark rule. The first committed state wins and the second is ignored. Resolving that case correctly requires a producer-owned revision or aggregate version.

## 5. Query API

```http
GET /orders/inventory-availability/{productId}
```

The route only accepts UUID product identifiers. The query reads only `orders_inventory_availability`.

Existing projection:

```http
HTTP/1.1 200 OK
Content-Type: application/json
```

```json
{
  "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11",
  "stockItemId": "b5a1c2d3-4e5f-4a6b-8c7d-9e0f1a2b3c4d",
  "onHand": 10,
  "reserved": 2,
  "available": 8,
  "sourceOccurredAt": "2026-11-24T12:00:00Z",
  "projectionUpdatedAt": "2026-11-24T12:00:01Z",
  "advisory": true,
  "consistency": "eventually_consistent"
}
```

Missing projection:

```http
HTTP/1.1 404 Not Found
Content-Type: application/problem+json
```

```json
{
  "type": "https://stockflow.example/problems/inventory-availability-not-found",
  "title": "Inventory availability projection not found",
  "status": 404,
  "detail": "No Inventory availability projection is available for this product yet. This does not mean that the product has no stock.",
  "advisory": true,
  "consistency": "eventually_consistent"
}
```

A missing projection must never be interpreted as zero stock. The endpoint must not query Inventory tables, repositories or models to fill missing data. Orders may not use this response to confirm or reject orders.

## 6. Initialization and reconciliation

A projection that never received the product's events has no row. Initialization and reconciliation use a controlled Inventory-owned export and Orders-owned import. Historical Outbox replay is not assumed.

The export establishes a reconciliation fence so a snapshot can repair divergence even when an event and the newer Inventory state share the same second:

1. Inventory runs `php artisan manager:inventory:stock-snapshot:export --output=<path>`. The export opens a transaction, takes an exclusive lock on the single row of `inventory_stock_mutation_fence`, reads `inventory_stock_items`, and computes `generatedAt` as the later of the current UTC time and the maximum row `updated_at`, truncated to a whole second and increased by one second.
2. The export sets `fence_until = generatedAt + 1 second`, holds the fence until that instant, then commits. It writes the JSON file through a temporary path, verifies that the full byte count was written, and renames it into place atomically, so a partial file is never exposed.
3. Every Inventory stock mutation enters through `StockItemTransaction`, which acquires a shared lock on the same fence row and waits while `fence_until` is in the future. This is the gate that keeps mutations out while the snapshot cut is established.
4. Orders runs `php artisan manager:orders:inventory-availability:import --input=<path>`. The import reads only the JSON file, validates `schemaVersion` (`1`), `generatedAt`, every row's identifiers, quantities and `sourceOccurredAt`, and duplicate `productId` values before opening a database transaction. It requires every row `sourceOccurredAt` to be strictly earlier than `generatedAt`, then applies all rows in one `TransactionalSession` transaction through `InventoryAvailabilityRepository::apply()`. No Orders code reads Inventory tables or instantiates Inventory classes.

Snapshot JSON contract:

```json
{
  "schemaVersion": 1,
  "generatedAt": "2026-11-24T12:00:01Z",
  "rows": [
    {
      "productId": "7b0f4a3e-2f41-4f4a-9d5e-0f2a6c1b8d11",
      "stockItemId": "b5a1c2d3-4e5f-4a6b-8c7d-9e0f1a2b3c4d",
      "onHand": 10,
      "reserved": 2,
      "sourceOccurredAt": "2026-11-24T12:00:00Z"
    }
  ]
}
```

- `generatedAt` and `sourceOccurredAt` are formatted in UTC with `Y-m-d\TH:i:s\Z`.
- The snapshot omits `available` (derived on Orders reads) and `aggregateVersion` (OD-002 remains open).
- `sourceOccurredAt` is the Inventory row `updated_at`, which is assigned by `MySqlStockItemRepository::save()` in UTC after the domain event's `occurredAt` was constructed. `updated_at >= occurredAt` holds for the committed state.
- `generatedAt` is a reconciliation watermark, not a wall-clock claim. It is strictly later than every included row watermark and strictly earlier than every stock mutation that starts after the export fence is released.

Watermark coordination and guarantee:

- Included events: a stock transaction that constructed an event before the export acquired the fence holds a shared lock on the fence row, so the export waits for it to commit. Its `occurredAt` is at most its row `updated_at`, which is at most `generatedAt - 1 second`.
- Post-export events: a stock transaction that starts after the export releases the fence waits until `fence_until`, then constructs its event. Its `occurredAt` is strictly later than `generatedAt`.
- Therefore snapshot and event watermarks never tie. A snapshot whose row `updated_at` equals the last applied event timestamp still has `generatedAt` greater than that event, so importing it advances the Orders watermark and repairs the divergence. This is the equal-second reconciliation guarantee.
- An old snapshot has an older `generatedAt`; it cannot overwrite a newer event because the strict Orders watermark rejects it as `STALE`.
- An event concurrent with the import either has `occurredAt > generatedAt` and wins the Orders row lock/watermark comparison, or has `occurredAt <= generatedAt` and is already reflected in the snapshot state. The InnoDB row locks and the atomic upsert resolve the race without a cross-context transaction.
- Re-importing the same snapshot is idempotent: missing products are `APPLIED`; existing projections with an equal or newer watermark resolve as `STALE`.
- OD-002 remains open. The fence orders snapshot state against live events; it does not order two distinct live events that share the same `occurredAt`. That still requires a producer-owned revision or aggregate version.
- The fence is verified with two real cross-transaction scenarios using independent MySQL connections and `performance_schema` lock observation: an open writer blocks the exporter until it commits and its state appears in the snapshot; a writer started during the export blocks on the fence and emits an event after `generatedAt`. The tests observe the actual `S`/`X` lock wait instead of inferring blocking from elapsed time.

Operational limits:

- Inventory stock writes pause for roughly one to two seconds per export, from fence acquisition until `fence_until`. Run exports during low traffic.
- The export holds an exclusive lock on the fence row and shared row locks on the stock items it reads. The Orders import holds InnoDB row locks for the duration of its single transaction.
- All Inventory stock write paths must go through `StockItemTransaction` and its `StockMutationGate`. A new write path that bypasses the gate invalidates the reconciliation guarantee.
- The `inventory_stock_mutation_fence` table must contain its seeded row. The migration creates it with `id = 1`.
- Event timestamps and row `updated_at` values come from Inventory hosts; the export uses the maximum row `updated_at` and the gate waits on its own clock. Assume synchronized UTC clocks. A large clock skew can lengthen the pause.
- Contract review trigger: any future change to Inventory event timestamp generation, `MySqlStockItemRepository::save()` timestamp semantics, timestamp precision, or the stock mutation gate requires reviewing the snapshot fence contract before rollout.

## 7. Operational notes

- Consumer queue and dead-letter routing follow the shared Inbox conventions in [inbox-operations.md](inbox-operations.md).
- The projection writes share the default application connection with the Inbox.
- Projection writes hold InnoDB row locks for the duration of the Inbox transaction. Keep the subscriber and its transaction short.
- A stale projection outcome is expected under out-of-order delivery. It is logged, commits the Inbox record and does not trigger a retry.
- Snapshot export briefly gates Inventory stock writes. Snapshot import applies all rows inside a single transaction and may hold InnoDB row locks while it runs. Run both during low traffic.
- A failed projection write rolls back both the projection row and the Inbox claim, allowing a safe retry or dead-letter.
