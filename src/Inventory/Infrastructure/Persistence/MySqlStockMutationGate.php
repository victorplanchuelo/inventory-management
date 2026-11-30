<?php

declare(strict_types=1);

namespace Manager\Inventory\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use LogicException;
use Manager\Inventory\Application\Stock\StockMutationGate;

final readonly class MySqlStockMutationGate implements StockMutationGate
{
	private const TABLE = 'inventory_stock_mutation_fence';
	private const ROW_ID = 1;

	public function __construct(private Connection $connection) {}

	public function enter(): void
	{
		$this->ensureTransactionIsActive();

		$row = $this->connection->table(self::TABLE)
			->where('id', self::ROW_ID)
			->sharedLock()
			->first();

		if ($row === null) {
			throw new LogicException('The Inventory stock mutation fence row is missing.');
		}

		$fenceUntil = $row->fence_until;

		if (!is_string($fenceUntil)) {
			return;
		}

		$this->waitUntil(new DateTimeImmutable($fenceUntil, new DateTimeZone('UTC')));
	}

	private function waitUntil(DateTimeImmutable $fenceUntil): void
	{
		while (true) {
			$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

			if ($now >= $fenceUntil) {
				return;
			}

			$remainingMicroseconds = (int) ceil(
				((float) $fenceUntil->format('U.u') - (float) $now->format('U.u')) * 1_000_000
			);

			if ($remainingMicroseconds <= 0) {
				return;
			}

			usleep(min($remainingMicroseconds, 1_000_000));
		}
	}

	private function ensureTransactionIsActive(): void
	{
		if ($this->connection->transactionLevel() === 0) {
			throw new LogicException('Inventory stock mutation gating requires an active transaction.');
		}
	}
}
