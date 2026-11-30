<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory\Application\Support;

use Manager\Inventory\Application\Stock\StockMutationGate;

final readonly class NoOpStockMutationGate implements StockMutationGate
{
	public function enter(): void {}
}
