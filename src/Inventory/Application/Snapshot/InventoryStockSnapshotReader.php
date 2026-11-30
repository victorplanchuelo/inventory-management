<?php

declare(strict_types=1);

namespace Manager\Inventory\Application\Snapshot;

interface InventoryStockSnapshotReader
{
	/**
	 * Read a consistent Inventory stock snapshot.
	 *
	 * Implementations must prevent Inventory stock mutations while the cut is
	 * being read and must return a generatedAt fence that is strictly later
	 * than every included row watermark and strictly earlier than every
	 * mutation that starts after the cut.
	 */
	public function readConsistent(): InventoryStockSnapshot;
}
