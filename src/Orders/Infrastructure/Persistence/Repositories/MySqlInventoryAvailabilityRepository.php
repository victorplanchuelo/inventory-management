<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use LogicException;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;

final readonly class MySqlInventoryAvailabilityRepository implements InventoryAvailabilityRepository
{
	private const TABLE = 'orders_inventory_availability';
	private const DATE_FORMAT = 'Y-m-d H:i:s';

	public function __construct(private Connection $connection) {}

	public function findByProductId(string $productId): ?InventoryAvailability
	{
		$row = $this->connection->table(self::TABLE)
			->where('product_id', $productId)
			->first();

		if ($row === null) {
			return null;
		}

		return new InventoryAvailability(
			(string) $row->product_id,
			(string) $row->stock_item_id,
			(int) $row->on_hand,
			(int) $row->reserved,
			$this->toDateTime((string) $row->source_occurred_at),
			$this->toDateTime((string) $row->updated_at),
		);
	}

	public function apply(InventoryAvailability $availability): ProjectionApplyOutcome
	{
		$this->ensureTransactionIsActive();

		$sourceOccurredAt = $this->utcDateTime($availability->sourceOccurredAt());
		$affectedRows = $this->connection->affectingStatement(
			sprintf(
				'INSERT INTO %1$s (product_id, stock_item_id, on_hand, reserved, source_occurred_at, updated_at) '
				. 'VALUES (?, ?, ?, ?, ?, ?) AS incoming '
				. 'ON DUPLICATE KEY UPDATE '
				. 'stock_item_id = IF(incoming.source_occurred_at > %1$s.source_occurred_at, incoming.stock_item_id, %1$s.stock_item_id), '
				. 'on_hand = IF(incoming.source_occurred_at > %1$s.source_occurred_at, incoming.on_hand, %1$s.on_hand), '
				. 'reserved = IF(incoming.source_occurred_at > %1$s.source_occurred_at, incoming.reserved, %1$s.reserved), '
				. 'updated_at = IF(incoming.source_occurred_at > %1$s.source_occurred_at, incoming.updated_at, %1$s.updated_at), '
				. 'source_occurred_at = IF(incoming.source_occurred_at > %1$s.source_occurred_at, incoming.source_occurred_at, %1$s.source_occurred_at)',
				self::TABLE
			),
			[
				$availability->productId(),
				$availability->stockItemId(),
				$availability->onHand(),
				$availability->reserved(),
				$sourceOccurredAt,
				$this->utcDateTime($availability->updatedAt()),
			]
		);

		return match ($affectedRows) {
			1, 2 => ProjectionApplyOutcome::APPLIED,
			0 => ProjectionApplyOutcome::STALE,
			default => throw new LogicException(sprintf(
				'The Inventory availability projection write returned the unexpected affected-row count <%d>.',
				$affectedRows
			)),
		};
	}

	private function ensureTransactionIsActive(): void
	{
		if ($this->connection->transactionLevel() === 0) {
			throw new LogicException('Inventory availability projection writes require an active transaction.');
		}
	}

	private function toDateTime(string $value): DateTimeImmutable
	{
		return new DateTimeImmutable($value, new DateTimeZone('UTC'));
	}

	private function utcDateTime(DateTimeImmutable $dateTime): string
	{
		return $dateTime
			->setTimezone(new DateTimeZone('UTC'))
			->format(self::DATE_FORMAT);
	}
}
