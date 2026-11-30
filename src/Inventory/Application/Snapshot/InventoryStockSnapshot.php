<?php

declare(strict_types=1);

namespace Manager\Inventory\Application\Snapshot;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class InventoryStockSnapshot
{
	public const SCHEMA_VERSION = 1;

	private int $schemaVersion;
	private DateTimeImmutable $generatedAt;

	/** @var list<InventoryStockSnapshotRow> */
	private array $rows;

	/**
	 * @param list<InventoryStockSnapshotRow> $rows
	 */
	public function __construct(
		int $schemaVersion,
		DateTimeImmutable $generatedAt,
		array $rows,
	) {
		if ($schemaVersion !== self::SCHEMA_VERSION) {
			throw new InvalidArgumentException(sprintf(
				'Unsupported Inventory stock snapshot schema version <%d>.',
				$schemaVersion
			));
		}

		$this->schemaVersion = $schemaVersion;
		$this->generatedAt = $generatedAt->setTimezone(new DateTimeZone('UTC'));
		$this->rows = $rows;
	}

	public function schemaVersion(): int
	{
		return $this->schemaVersion;
	}

	public function generatedAt(): DateTimeImmutable
	{
		return $this->generatedAt;
	}

	/**
	 * @return list<InventoryStockSnapshotRow>
	 */
	public function rows(): array
	{
		return $this->rows;
	}
}
