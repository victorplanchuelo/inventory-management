<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Application;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Manager\Orders\Application\InventoryAvailability\Import\Exception\InvalidInventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Import\ImportInventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Import\InventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Update\UpdateInventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;
use Manager\Orders\Infrastructure\IntegrationEvent\InventoryStockProjectionSubscriber;
use Manager\Orders\Infrastructure\Persistence\Repositories\MySqlInventoryAvailabilityRepository;
use Manager\Shared\Application\Inbox\InboxConsumerValidator;
use Manager\Shared\Application\Inbox\InboxProcessor;
use Manager\Shared\Infrastructure\Database\MySqlTransactionalSession;
use Manager\Shared\Infrastructure\Inbox\MySqlInboxStoreFactory;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Integration\Orders\Infrastructure\IntegrationEvent\Support\ObservingInventoryAvailabilityRepository;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\IntegrationEvent\IntegrationEventFixture;
use Throwable;

final class ImportInventoryAvailabilitySnapshotTest extends OrdersIntegrationTestCase
{
	private InventoryAvailabilityRepository $repository;
	private ImportInventoryAvailabilitySnapshot $import;
	private InboxProcessor $processor;
	private InventoryStockProjectionSubscriber $subscriber;

	protected function setUp(): void
	{
		parent::setUp();

		$this->repository = $this->service(InventoryAvailabilityRepository::class);
		$this->import = $this->service(ImportInventoryAvailabilitySnapshot::class);
		$this->processor = $this->service(InboxProcessor::class);
		$this->subscriber = $this->service(InventoryStockProjectionSubscriber::class);
	}

	#[Test]
	public function it_should_create_projections_from_a_valid_snapshot(): void
	{
		$firstProductId = $this->trackNewProduct();
		$firstStockItemId = UuidMother::create();
		$secondProductId = $this->trackNewProduct();
		$secondStockItemId = UuidMother::create();

		$result = ($this->import)($this->snapshot([
			[
				'productId' => $firstProductId,
				'stockItemId' => $firstStockItemId,
				'onHand' => 10,
				'reserved' => 2,
				'sourceOccurredAt' => '2026-11-24T12:00:00Z',
			],
			[
				'productId' => $secondProductId,
				'stockItemId' => $secondStockItemId,
				'onHand' => 5,
				'reserved' => 5,
				'sourceOccurredAt' => '2026-11-24T12:05:00Z',
			],
		], '2026-11-24T12:10:00Z'));

		self::assertSame(2, $result->total());
		self::assertSame(2, $result->applied());
		self::assertSame(0, $result->stale());

		$first = $this->repository->findByProductId($firstProductId);
		$second = $this->repository->findByProductId($secondProductId);

		self::assertNotNull($first);
		self::assertSame($firstStockItemId, $first->stockItemId());
		self::assertSame(10, $first->onHand());
		self::assertSame(2, $first->reserved());
		self::assertSame(8, $first->available());
		self::assertSame('2026-11-24T12:10:00Z', $first->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));

		self::assertNotNull($second);
		self::assertSame($secondStockItemId, $second->stockItemId());
		self::assertSame(5, $second->onHand());
		self::assertSame(5, $second->reserved());
		self::assertSame(0, $second->available());
		self::assertSame('2026-11-24T12:10:00Z', $second->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_update_a_stale_projection_with_a_newer_snapshot_row(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$this->seedProjection($productId, $stockItemId, 10, 2, '2026-11-24T12:00:00Z');

		$result = ($this->import)($this->snapshot([
			[
				'productId' => $productId,
				'stockItemId' => $stockItemId,
				'onHand' => 14,
				'reserved' => 3,
				'sourceOccurredAt' => '2026-11-24T12:05:00Z',
			],
		], '2026-11-24T12:10:00Z'));

		self::assertSame(1, $result->total());
		self::assertSame(1, $result->applied());
		self::assertSame(0, $result->stale());

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(14, $projection->onHand());
		self::assertSame(3, $projection->reserved());
		self::assertSame('2026-11-24T12:10:00Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_repair_an_equal_second_projection_with_a_newer_snapshot(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$this->seedProjection($productId, $stockItemId, 10, 2, '2026-11-24T12:00:00Z');

		$result = ($this->import)($this->snapshot([
			[
				'productId' => $productId,
				'stockItemId' => $stockItemId,
				'onHand' => 14,
				'reserved' => 3,
				'sourceOccurredAt' => '2026-11-24T12:00:00Z',
			],
		], '2026-11-24T12:00:01Z'));

		self::assertSame(1, $result->total());
		self::assertSame(1, $result->applied());
		self::assertSame(0, $result->stale());

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(14, $projection->onHand());
		self::assertSame(3, $projection->reserved());
		self::assertSame('2026-11-24T12:00:01Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_not_overwrite_a_newer_projection_with_an_older_snapshot_row(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$this->seedProjection($productId, $stockItemId, 20, 4, '2026-11-24T12:30:00Z');

		$result = ($this->import)($this->snapshot([
			[
				'productId' => $productId,
				'stockItemId' => $stockItemId,
				'onHand' => 10,
				'reserved' => 1,
				'sourceOccurredAt' => '2026-11-24T12:15:00Z',
			],
		], '2026-11-24T12:20:00Z'));

		self::assertSame(1, $result->total());
		self::assertSame(0, $result->applied());
		self::assertSame(1, $result->stale());

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(20, $projection->onHand());
		self::assertSame(4, $projection->reserved());
		self::assertSame('2026-11-24T12:30:00Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_apply_all_rows_in_one_transaction_and_roll_back_on_failure(): void
	{
		$firstProductId = $this->trackNewProduct();
		$secondProductId = $this->trackNewProduct();
		$decorated = $this->repository;

		$failingOnSecondRow = new class($decorated) implements InventoryAvailabilityRepository {
			private int $calls = 0;

			public function __construct(private readonly InventoryAvailabilityRepository $decorated) {}

			public function findByProductId(string $productId): ?InventoryAvailability
			{
				return $this->decorated->findByProductId($productId);
			}

			public function apply(InventoryAvailability $availability): ProjectionApplyOutcome
			{
				$this->calls++;

				if ($this->calls === 2) {
					throw new RuntimeException('snapshot apply failed on second row');
				}

				return $this->decorated->apply($availability);
			}
		};

		$import = new ImportInventoryAvailabilitySnapshot(
			$failingOnSecondRow,
			$this->service(MySqlTransactionalSession::class)
		);

		try {
			$import($this->snapshot([
				[
					'productId' => $firstProductId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 10,
					'reserved' => 1,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
				[
					'productId' => $secondProductId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 15,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T12:01:00Z',
				],
			], '2026-11-24T12:02:00Z'));
			self::fail('A transaction failure was expected.');
		} catch (RuntimeException $exception) {
			self::assertSame('snapshot apply failed on second row', $exception->getMessage());
		}

		self::assertNull($this->repository->findByProductId($firstProductId));
		self::assertNull($this->repository->findByProductId($secondProductId));
		self::assertSame(0, $this->connection->transactionLevel());
	}

	#[Test]
	public function it_should_reject_an_invalid_snapshot_without_partial_changes(): void
	{
		$firstProductId = $this->trackNewProduct();
		$secondProductId = $this->trackNewProduct();

		try {
			($this->import)($this->snapshot([
				[
					'productId' => $firstProductId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
				[
					'productId' => $secondProductId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 5,
					'reserved' => 8,
					'sourceOccurredAt' => '2026-11-24T12:01:00Z',
				],
			], '2026-11-24T12:02:00Z'));
			self::fail('An invalid snapshot row was expected to throw.');
		} catch (InvalidInventoryAvailabilitySnapshot) {
		}

		self::assertNull($this->repository->findByProductId($firstProductId));
		self::assertNull($this->repository->findByProductId($secondProductId));
	}

	#[Test]
	public function it_should_reject_duplicate_product_ids(): void
	{
		$productId = $this->trackNewProduct();

		try {
			($this->import)($this->snapshot([
				[
					'productId' => $productId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
				[
					'productId' => $productId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 12,
					'reserved' => 3,
					'sourceOccurredAt' => '2026-11-24T12:05:00Z',
				],
			], '2026-11-24T12:10:00Z'));
			self::fail('Duplicate product IDs were expected to throw.');
		} catch (InvalidInventoryAvailabilitySnapshot $exception) {
			self::assertStringContainsString('duplicate product identifier', $exception->getMessage());
		}

		self::assertNull($this->repository->findByProductId($productId));
	}

	#[Test]
	public function it_should_reject_a_row_whose_watermark_is_not_strictly_before_the_snapshot_generation(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		try {
			($this->import)($this->snapshot([
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
			], '2026-11-24T12:00:00Z'));
			self::fail('A row watermark equal to generatedAt was expected to throw.');
		} catch (InvalidInventoryAvailabilitySnapshot $exception) {
			self::assertStringContainsString('must be strictly earlier than generatedAt', $exception->getMessage());
		}

		self::assertNull($this->repository->findByProductId($productId));
	}

	#[Test]
	public function it_should_be_idempotent_when_reimported(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();
		$snapshot = $this->snapshot([
			[
				'productId' => $productId,
				'stockItemId' => $stockItemId,
				'onHand' => 18,
				'reserved' => 6,
				'sourceOccurredAt' => '2026-11-24T12:00:00Z',
			],
		], '2026-11-24T12:10:00Z');

		$first = ($this->import)($snapshot);
		$second = ($this->import)($snapshot);

		self::assertSame(1, $first->applied());
		self::assertSame(0, $first->stale());
		self::assertSame(0, $second->applied());
		self::assertSame(1, $second->stale());

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(18, $projection->onHand());
		self::assertSame(6, $projection->reserved());
		self::assertSame('2026-11-24T12:10:00Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_preserve_events_applied_during_the_import(): void
	{
		$firstProductId = $this->trackNewProduct();
		$firstStockItemId = UuidMother::create();
		$secondProductId = $this->trackNewProduct();
		$secondStockItemId = UuidMother::create();
		$concurrentEventId = UuidMother::create();
		$this->trackEvent($concurrentEventId);

		$callCount = 0;
		$repository = new ObservingInventoryAvailabilityRepository(
			$this->repository,
			function () use (&$callCount, $secondProductId, $secondStockItemId, $concurrentEventId): void {
				$callCount++;

				if ($callCount !== 2) {
					return;
				}

				$this->processEventOnDedicatedConnection(
					$concurrentEventId,
					$secondProductId,
					$secondStockItemId,
					99,
					4,
					'2026-11-24T12:00:25Z'
				);
			}
		);

		$import = new ImportInventoryAvailabilitySnapshot($repository, $this->service(MySqlTransactionalSession::class));

		$result = $import($this->snapshot([
			[
				'productId' => $firstProductId,
				'stockItemId' => $firstStockItemId,
				'onHand' => 10,
				'reserved' => 2,
				'sourceOccurredAt' => '2026-11-24T12:00:10Z',
			],
			[
				'productId' => $secondProductId,
				'stockItemId' => $secondStockItemId,
				'onHand' => 15,
				'reserved' => 5,
				'sourceOccurredAt' => '2026-11-24T12:00:10Z',
			],
		], '2026-11-24T12:00:20Z'));

		self::assertSame(2, $result->total());
		self::assertSame(1, $result->applied());
		self::assertSame(1, $result->stale());

		$secondProjection = $this->repository->findByProductId($secondProductId);
		self::assertNotNull($secondProjection);
		self::assertSame(99, $secondProjection->onHand());
		self::assertSame(4, $secondProjection->reserved());
		self::assertSame('2026-11-24T12:00:25Z', $secondProjection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_compare_snapshot_and_event_timestamps_in_utc_when_the_mysql_session_timezone_is_not_utc(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();
		$eventId = UuidMother::create();
		$this->trackEvent($eventId);

		$this->withSessionTimeZone('+02:00', function () use ($eventId, $productId, $stockItemId): void {
			$event = IntegrationEventFixture::envelope([
				'eventId' => $eventId,
				'eventName' => 'inventory.stock_added',
				'eventVersion' => '1',
				'aggregateType' => 'stock_item',
				'aggregateId' => $stockItemId,
				'aggregateVersion' => null,
				'occurredAt' => '2026-11-24T12:00:10Z',
				'payload' => [
					'stockItemId' => $stockItemId,
					'productId' => $productId,
					'addedQuantity' => 10,
					'onHand' => 20,
					'reserved' => 5,
					'available' => 15,
				],
			]);

			$this->processor->process($event, $this->subscriber);

			$olderResult = ($this->import)($this->snapshot([
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 10,
					'reserved' => 1,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
			], '2026-11-24T12:00:05Z'));

			self::assertSame(0, $olderResult->applied());
			self::assertSame(1, $olderResult->stale());

			$newerResult = ($this->import)($this->snapshot([
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 25,
					'reserved' => 3,
					'sourceOccurredAt' => '2026-11-24T12:00:15Z',
				],
			], '2026-11-24T12:00:20Z'));

			self::assertSame(1, $newerResult->applied());
			self::assertSame(0, $newerResult->stale());
		});

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(25, $projection->onHand());
		self::assertSame(3, $projection->reserved());
		self::assertSame('2026-11-24T12:00:20Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_store_imported_timestamps_in_utc_when_the_mysql_session_timezone_is_not_utc(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$this->withSessionTimeZone('+03:00', function () use ($productId, $stockItemId): void {
			($this->import)($this->snapshot([
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 12,
					'reserved' => 4,
					'sourceOccurredAt' => '2026-11-24T08:15:30Z',
				],
			], '2026-11-24T08:15:40Z'));
		});

		$row = $this->connection->table('orders_inventory_availability')
			->where('product_id', $productId)
			->first();

		self::assertNotNull($row);
		self::assertSame('2026-11-24 08:15:40', $row->source_occurred_at);

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame('UTC', $projection->sourceOccurredAt()->getTimezone()->getName());
		self::assertSame('UTC', $projection->updatedAt()->getTimezone()->getName());
		self::assertSame('2026-11-24T08:15:40Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private function snapshot(array $rows, string $generatedAt): InventoryAvailabilitySnapshot
	{
		return new InventoryAvailabilitySnapshot(new DateTimeImmutable($generatedAt, new DateTimeZone('UTC')), $rows,);
	}

	private function trackNewProduct(): string
	{
		$productId = UuidMother::create();
		$this->trackProduct($productId);

		return $productId;
	}

	private function seedProjection(
		string $productId,
		string $stockItemId,
		int $onHand,
		int $reserved,
		string $sourceOccurredAt,
	): void {
		$this->connection->transaction(function () use (
			$productId,
			$stockItemId,
			$onHand,
			$reserved,
			$sourceOccurredAt,
		): void {
			$this->repository->apply(new InventoryAvailability(
				$productId,
				$stockItemId,
				$onHand,
				$reserved,
				new DateTimeImmutable($sourceOccurredAt),
				new DateTimeImmutable('now', new DateTimeZone('UTC')),
			));
		});
	}

	private function processEventOnDedicatedConnection(
		string $eventId,
		string $productId,
		string $stockItemId,
		int $onHand,
		int $reserved,
		string $occurredAt,
	): void {
		$defaultConnection = config('database.default');
		$dedicatedName = 'orders_snapshot_concurrent_event';
		config([
			sprintf('database.connections.%s', $dedicatedName) => config(sprintf('database.connections.%s', $defaultConnection)),
		]);

		/** @var Connection $dedicatedConnection */
		$dedicatedConnection = DB::connection($dedicatedName);

		try {
			$session = new MySqlTransactionalSession($dedicatedConnection);
			/** @var array<string, string> $contexts */
			$contexts = config('inbox.contexts', []);
			$processor = new InboxProcessor(
				$session,
				new MySqlInboxStoreFactory($dedicatedConnection, $contexts),
				$this->service(InboxConsumerValidator::class),
			);
			$subscriber = new InventoryStockProjectionSubscriber(
				new UpdateInventoryAvailability(new MySqlInventoryAvailabilityRepository($dedicatedConnection)),
				$this->service(LoggerInterface::class),
			);

			$event = IntegrationEventFixture::envelope([
				'eventId' => $eventId,
				'eventName' => 'inventory.stock_added',
				'eventVersion' => '1',
				'aggregateType' => 'stock_item',
				'aggregateId' => $stockItemId,
				'aggregateVersion' => null,
				'occurredAt' => $occurredAt,
				'payload' => [
					'stockItemId' => $stockItemId,
					'productId' => $productId,
					'addedQuantity' => $onHand,
					'onHand' => $onHand,
					'reserved' => $reserved,
					'available' => $onHand - $reserved,
				],
			]);

			$processor->process($event, $subscriber);
		} catch (Throwable $error) {
			throw $error;
		} finally {
			DB::purge($dedicatedName);
		}
	}
}
