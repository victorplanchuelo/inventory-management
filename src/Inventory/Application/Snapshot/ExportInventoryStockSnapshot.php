<?php

declare(strict_types=1);

namespace Manager\Inventory\Application\Snapshot;

final readonly class ExportInventoryStockSnapshot
{
	public function __construct(private InventoryStockSnapshotReader $reader) {}

	public function __invoke(): InventoryStockSnapshot
	{
		return $this->reader->readConsistent();
	}
}
