<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory;

use Illuminate\Database\Connection;
use LogicException;
use Manager\Shared\Infrastructure\Outbox\OutboxConnectionFactory;
use Tests\Shared\Infrastructure\PhpUnit\InfrastructureTestCase;

abstract class InventoryIntegrationTestCase extends InfrastructureTestCase
{
	protected Connection $connection;

	/** @var list<string> */
	private array $stockItemIds = [];

	/** @var list<string> */
	private array $reservationIds = [];

	/** @var list<string> */
	private array $outboxEventIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->stockItemIds = [];
		$this->reservationIds = [];
		$this->outboxEventIds = [];
		$this->connection = app(OutboxConnectionFactory::class)->connection();
	}

	protected function tearDown(): void
	{
		try {
			$this->cleanUp();
		} finally {
			parent::tearDown();
		}
	}

	protected function trackStockItem(string $id): void
	{
		$this->stockItemIds[] = $id;
	}

	protected function trackReservation(string $id): void
	{
		$this->reservationIds[] = $id;
	}

	protected function trackOutboxEvent(string $eventId): void
	{
		$this->outboxEventIds[] = $eventId;
	}

	protected function withSessionTimeZone(string $timeZone, callable $operation): void
	{
		$originalTimeZone = $this->sessionTimeZone();
		$this->setSessionTimeZone($timeZone);

		try {
			$operation();
		} finally {
			$this->setSessionTimeZone($originalTimeZone);
		}
	}

	private function sessionTimeZone(): string
	{
		$row = $this->connection->selectOne('SELECT @@session.time_zone AS time_zone');

		if (!is_object($row) || !isset($row->time_zone) || !is_string($row->time_zone)) {
			throw new LogicException('The MySQL session time zone could not be read.');
		}

		return $row->time_zone;
	}

	private function setSessionTimeZone(string $timeZone): void
	{
		$this->connection->statement(sprintf(
			'SET SESSION time_zone = %s',
			$this->connection->getPdo()->quote($timeZone)
		));
	}

	private function cleanUp(): void
	{
		if ($this->outboxEventIds !== []) {
			$this->connection->table('outbox')
				->whereIn('event_id', $this->outboxEventIds)
				->delete();
		}

		if ($this->stockItemIds !== []) {
			$this->connection->table('inventory_stock_reservations')
				->whereIn('stock_item_id', $this->stockItemIds)
				->delete();
		}

		if ($this->reservationIds !== []) {
			$this->connection->table('inventory_stock_reservations')
				->whereIn('id', $this->reservationIds)
				->delete();
		}

		if ($this->stockItemIds !== []) {
			$this->connection->table('inventory_stock_items')
				->whereIn('id', $this->stockItemIds)
				->delete();
		}
	}
}
