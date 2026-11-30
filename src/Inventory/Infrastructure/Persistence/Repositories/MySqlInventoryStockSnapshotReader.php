<?php

declare(strict_types=1);

namespace Manager\Inventory\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use LogicException;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshotReader;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshotRow;

final readonly class MySqlInventoryStockSnapshotReader implements InventoryStockSnapshotReader
{
	private const TABLE = 'inventory_stock_items';
	private const FENCE_TABLE = 'inventory_stock_mutation_fence';
	private const FENCE_ROW_ID = 1;
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	public function __construct(private Connection $connection) {}

	public function readConsistent(): InventoryStockSnapshot
	{
		return $this->connection->transaction(function (): InventoryStockSnapshot {
			$this->lockFence();

			$rows = $this->connection->table(self::TABLE)
				->sharedLock()
				->orderBy('product_id')
				->get();

			$snapshotRows = [];
			$latestRowUpdatedAt = null;

			foreach ($rows as $row) {
				$updatedAt = new DateTimeImmutable((string) $row->updated_at, new DateTimeZone('UTC'));

				$snapshotRows[] = new InventoryStockSnapshotRow(
					(string) $row->product_id,
					(string) $row->id,
					(int) $row->on_hand,
					(int) $row->reserved,
					$updatedAt,
				);

				if ($latestRowUpdatedAt === null || $updatedAt > $latestRowUpdatedAt) {
					$latestRowUpdatedAt = $updatedAt;
				}
			}

			$readAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
			$base = $latestRowUpdatedAt !== null && $latestRowUpdatedAt > $readAt
				? $latestRowUpdatedAt
				: $readAt;
			$generatedAt = $base
				->setTime((int) $base->format('H'), (int) $base->format('i'), (int) $base->format('s'))
				->modify('+1 second');
			$releaseAt = $generatedAt->modify('+1 second');

			$updated = $this->connection->table(self::FENCE_TABLE)
				->where('id', self::FENCE_ROW_ID)
				->update(['fence_until' => $releaseAt->format(self::DATE_FORMAT)]);

			if ($updated !== 1) {
				throw new LogicException('The Inventory stock mutation fence row could not be updated.');
			}

			$this->sleepUntil($releaseAt);

			return new InventoryStockSnapshot(InventoryStockSnapshot::SCHEMA_VERSION, $generatedAt, $snapshotRows,);
		});
	}

	private function lockFence(): void
	{
		$row = $this->connection->table(self::FENCE_TABLE)
			->where('id', self::FENCE_ROW_ID)
			->lockForUpdate()
			->first();

		if ($row === null) {
			throw new LogicException('The Inventory stock mutation fence row is missing.');
		}
	}

	private function sleepUntil(DateTimeImmutable $releaseAt): void
	{
		while (true) {
			$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

			if ($now >= $releaseAt) {
				return;
			}

			$remainingMicroseconds = (int) ceil(
				((float) $releaseAt->format('U.u') - (float) $now->format('U.u')) * 1_000_000
			);

			if ($remainingMicroseconds <= 0) {
				return;
			}

			usleep(min($remainingMicroseconds, 1_000_000));
		}
	}
}
