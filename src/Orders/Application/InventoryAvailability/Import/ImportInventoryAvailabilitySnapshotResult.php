<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import;

final readonly class ImportInventoryAvailabilitySnapshotResult
{
	public function __construct(
		private int $total,
		private int $applied,
		private int $stale,
	) {}

	public function total(): int
	{
		return $this->total;
	}

	public function applied(): int
	{
		return $this->applied;
	}

	public function stale(): int
	{
		return $this->stale;
	}
}
