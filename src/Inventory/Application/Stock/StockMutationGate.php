<?php

declare(strict_types=1);

namespace Manager\Inventory\Application\Stock;

interface StockMutationGate
{
	/**
	 * Enter the stock mutation critical section.
	 *
	 * Implementations must be called inside an active transaction and must
	 * block while a snapshot reconciliation fence is active.
	 */
	public function enter(): void;
}
