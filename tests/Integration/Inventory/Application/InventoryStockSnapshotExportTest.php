<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application;

use DateTimeImmutable;
use DateTimeZone;
use Manager\Inventory\Application\AddStock\AddStockCommand;
use Manager\Inventory\Application\AddStock\AddStockCommandHandler;
use Manager\Inventory\Application\RegisterInitialStock\RegisterInitialStockCommand;
use Manager\Inventory\Application\RegisterInitialStock\RegisterInitialStockCommandHandler;
use Manager\Inventory\Application\ReserveStock\ReserveStockCommand;
use Manager\Inventory\Application\ReserveStock\ReserveStockCommandHandler;
use Manager\Inventory\Application\Snapshot\ExportInventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshotRow;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Inventory\InventoryIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;

final class InventoryStockSnapshotExportTest extends InventoryIntegrationTestCase
{
	private ExportInventoryStockSnapshot $export;

	/** @var list<string> */
	private array $productIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->productIds = [];
		$this->export = $this->service(ExportInventoryStockSnapshot::class);
	}

	protected function tearDown(): void
	{
		if ($this->productIds !== []) {
			$stockItemIds = $this->connection->table('inventory_stock_items')
				->whereIn('product_id', $this->productIds)
				->pluck('id')
				->all();

			foreach ($stockItemIds as $stockItemId) {
				if (is_string($stockItemId)) {
					$this->trackStockItem($stockItemId);
				}
			}

			if ($stockItemIds !== []) {
				$eventIds = $this->connection->table('outbox')
					->whereIn('aggregate_id', $stockItemIds)
					->pluck('event_id')
					->all();

				foreach ($eventIds as $eventId) {
					if (is_string($eventId)) {
						$this->trackOutboxEvent($eventId);
					}
				}
			}
		}

		parent::tearDown();
	}

	#[Test]
	public function it_should_export_every_stock_item_with_its_current_quantities(): void
	{
		$firstStockItemId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondStockItemId = UuidMother::create();
		$secondProductId = UuidMother::create();

		$this->insertStockItem($firstStockItemId, $firstProductId, 15, 4, '2026-11-24 10:00:00');
		$this->insertStockItem($secondStockItemId, $secondProductId, 8, 0, '2026-11-24 11:00:00');

		$snapshot = ($this->export)();
		$rowsByProductId = $this->indexByProductId($snapshot);

		self::assertSame(InventoryStockSnapshot::SCHEMA_VERSION, $snapshot->schemaVersion());
		self::assertSame('UTC', $snapshot->generatedAt()->getTimezone()->getName());
		self::assertCount(2, $snapshot->rows());

		self::assertArrayHasKey($firstProductId, $rowsByProductId);
		self::assertSame($firstStockItemId, $rowsByProductId[$firstProductId]->stockItemId());
		self::assertSame(15, $rowsByProductId[$firstProductId]->onHand());
		self::assertSame(4, $rowsByProductId[$firstProductId]->reserved());

		self::assertArrayHasKey($secondProductId, $rowsByProductId);
		self::assertSame($secondStockItemId, $rowsByProductId[$secondProductId]->stockItemId());
		self::assertSame(8, $rowsByProductId[$secondProductId]->onHand());
		self::assertSame(0, $rowsByProductId[$secondProductId]->reserved());
	}

	#[Test]
	public function it_should_use_the_row_updated_at_as_the_source_watermark(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 12, 3, '2026-11-24 14:15:16');

		$snapshot = ($this->export)();
		$rowsByProductId = $this->indexByProductId($snapshot);

		self::assertArrayHasKey($productId, $rowsByProductId);
		self::assertSame('2026-11-24T14:15:16Z', $rowsByProductId[$productId]->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_export_an_empty_snapshot_when_no_stock_items_exist(): void
	{
		$snapshot = ($this->export)();

		self::assertSame(InventoryStockSnapshot::SCHEMA_VERSION, $snapshot->schemaVersion());
		self::assertSame([], $snapshot->rows());
	}

	#[Test]
	public function it_should_export_a_watermark_not_earlier_than_the_originating_event_occurred_at(): void
	{
		$productId = UuidMother::create();
		$this->productIds[] = $productId;

		$this->service(RegisterInitialStockCommandHandler::class)(new RegisterInitialStockCommand($productId, 20));
		$this->service(AddStockCommandHandler::class)(new AddStockCommand($productId, 5));
		$this->service(ReserveStockCommandHandler::class)(new ReserveStockCommand($productId, UuidMother::create(), 7));

		$stockItemRow = $this->connection->table('inventory_stock_items')
			->where('product_id', $productId)
			->first();

		self::assertNotNull($stockItemRow);

		$latestEventOccurredAt = $this->connection->table('outbox')
			->where('aggregate_id', $stockItemRow->id)
			->max('occurred_at');

		self::assertIsString($latestEventOccurredAt);

		$snapshot = ($this->export)();
		$rowsByProductId = $this->indexByProductId($snapshot);

		self::assertArrayHasKey($productId, $rowsByProductId);
		$exportedRow = $rowsByProductId[$productId];
		$eventTime = new DateTimeImmutable($latestEventOccurredAt, new DateTimeZone('UTC'));

		self::assertSame(25, $exportedRow->onHand());
		self::assertSame(7, $exportedRow->reserved());
		self::assertSame(
			(new DateTimeImmutable((string) $stockItemRow->updated_at, new DateTimeZone('UTC')))->getTimestamp(),
			$exportedRow->sourceOccurredAt()->getTimestamp()
		);
		self::assertGreaterThanOrEqual($eventTime->getTimestamp(), $exportedRow->sourceOccurredAt()->getTimestamp());
		self::assertGreaterThan($exportedRow->sourceOccurredAt(), $snapshot->generatedAt());
	}

	#[Test]
	public function it_should_export_a_generation_fence_strictly_after_every_row_watermark(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$updatedAt = gmdate('Y-m-d H:i:s');
		$this->insertStockItem($stockItemId, $productId, 10, 2, $updatedAt);

		$startedAt = microtime(true);
		$snapshot = ($this->export)();
		$elapsed = microtime(true) - $startedAt;
		$rowsByProductId = $this->indexByProductId($snapshot);

		self::assertGreaterThanOrEqual(0.9, $elapsed);

		self::assertArrayHasKey($productId, $rowsByProductId);
		self::assertSame($updatedAt, $rowsByProductId[$productId]->sourceOccurredAt()->format('Y-m-d H:i:s'));
		self::assertGreaterThan($rowsByProductId[$productId]->sourceOccurredAt(), $snapshot->generatedAt());

		$fenceUntil = $this->connection->table('inventory_stock_mutation_fence')
			->where('id', 1)
			->value('fence_until');

		self::assertIsString($fenceUntil);
		self::assertSame($snapshot->generatedAt()->modify('+1 second')->format('Y-m-d H:i:s'), $fenceUntil);
	}

	#[Test]
	public function it_should_block_stock_mutations_while_the_fence_is_active(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10, 0, '2026-11-24 10:00:00');

		$fenceUntil = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+2 seconds');
		$this->connection->table('inventory_stock_mutation_fence')
			->where('id', 1)
			->update(['fence_until' => $fenceUntil->format('Y-m-d H:i:s')]);

		$startedAt = microtime(true);
		$this->service(AddStockCommandHandler::class)(new AddStockCommand($productId, 5));
		$elapsed = microtime(true) - $startedAt;

		self::assertGreaterThanOrEqual(0.8, $elapsed);

		$row = $this->connection->table('inventory_stock_items')
			->where('id', $stockItemId)
			->first();

		self::assertNotNull($row);
		self::assertSame(15, (int) $row->on_hand);
	}

	#[Test]
	public function it_should_export_utc_watermarks_when_the_mysql_session_timezone_is_not_utc(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10, 2, '2026-11-24 09:30:00');

		$this->withSessionTimeZone('+02:00', function () use ($productId): void {
			$snapshot = ($this->export)();
			$rowsByProductId = $this->indexByProductId($snapshot);

			self::assertArrayHasKey($productId, $rowsByProductId);
			self::assertSame('UTC', $rowsByProductId[$productId]->sourceOccurredAt()->getTimezone()->getName());
			self::assertSame(
				'2026-11-24T09:30:00Z',
				$rowsByProductId[$productId]->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z')
			);
		});
	}

	private function insertStockItem(
		string $stockItemId,
		string $productId,
		int $onHand,
		int $reserved,
		string $updatedAt,
	): void {
		$this->trackStockItem($stockItemId);

		$this->connection->table('inventory_stock_items')->insert([
			'id' => $stockItemId,
			'product_id' => $productId,
			'on_hand' => $onHand,
			'reserved' => $reserved,
			'created_at' => $updatedAt,
			'updated_at' => $updatedAt,
		]);
	}

	/**
	 * @return array<string, InventoryStockSnapshotRow>
	 */
	private function indexByProductId(InventoryStockSnapshot $snapshot): array
	{
		$indexed = [];

		foreach ($snapshot->rows() as $row) {
			$indexed[$row->productId()] = $row;
		}

		return $indexed;
	}
}
