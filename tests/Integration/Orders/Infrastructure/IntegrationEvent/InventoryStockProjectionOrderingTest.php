<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\IntegrationEvent;

use DateTimeImmutable;
use Manager\Orders\Application\InventoryAvailability\Update\InventoryStockState;
use Manager\Orders\Application\InventoryAvailability\Update\UpdateInventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;
use Manager\Orders\Infrastructure\IntegrationEvent\InventoryStockProjectionSubscriber;
use Manager\Shared\Application\Inbox\InboxProcessingResult;
use Manager\Shared\Application\Inbox\InboxProcessor;
use Manager\Shared\Application\IntegrationEvent\IntegrationEventEnvelope;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\IntegrationEvent\IntegrationEventFixture;
use Tests\Shared\Infrastructure\PhpUnit\CollectingLogger;

final class InventoryStockProjectionOrderingTest extends OrdersIntegrationTestCase
{
	private InboxProcessor $processor;
	private InventoryStockProjectionSubscriber $subscriber;

	protected function setUp(): void
	{
		parent::setUp();

		$this->processor = $this->service(InboxProcessor::class);
		$this->subscriber = $this->service(InventoryStockProjectionSubscriber::class);
	}

	#[Test]
	public function it_should_apply_an_event_when_no_projection_exists(): void
	{
		$event = $this->event('2026-11-24T12:00:00Z', 10, 3);

		self::assertSame(InboxProcessingResult::PROCESSED, $this->process($event));

		$this->assertProjection($event, 10, 3, '2026-11-24 12:00:00');
	}

	#[Test]
	public function it_should_apply_a_newer_event(): void
	{
		$productId = UuidMother::create();
		$this->process($this->event('2026-11-24T12:00:00Z', 10, 3, $productId));
		$newer = $this->event('2026-11-24T13:00:00Z', 12, 5, $productId);

		self::assertSame(InboxProcessingResult::PROCESSED, $this->process($newer));

		$this->assertProjection($newer, 12, 5, '2026-11-24 13:00:00');
	}

	#[Test]
	public function it_should_ignore_an_older_event(): void
	{
		$productId = UuidMother::create();
		$newer = $this->event('2026-11-24T13:00:00Z', 12, 5, $productId);
		$this->process($newer);

		$older = $this->event('2026-11-24T12:00:00Z', 10, 3, $productId);

		self::assertSame(InboxProcessingResult::PROCESSED, $this->process($older));

		$this->assertProjection($newer, 12, 5, '2026-11-24 13:00:00');
		$this->assertInboxOutcome($older, 'processed');
	}

	#[Test]
	public function it_should_ignore_an_event_with_the_same_source_time(): void
	{
		$productId = UuidMother::create();
		$first = $this->event('2026-11-24T12:00:00Z', 10, 3, $productId);
		$this->process($first);

		$equal = $this->event('2026-11-24T12:00:00Z', 4, 0, $productId);

		self::assertSame(InboxProcessingResult::PROCESSED, $this->process($equal));

		$this->assertProjection($first, 10, 3, '2026-11-24 12:00:00');
		$this->assertInboxOutcome($equal, 'processed');
	}

	#[Test]
	public function it_should_preserve_the_newer_projection_when_an_older_event_arrives_after_it(): void
	{
		$productId = UuidMother::create();
		$this->process($this->event('2026-11-24T12:00:00Z', 10, 3, $productId));
		$newest = $this->event('2026-11-24T14:00:00Z', 15, 6, $productId);
		$this->process($newest);
		$this->process($this->event('2026-11-24T13:00:00Z', 12, 5, $productId));

		$this->assertProjection($newest, 15, 6, '2026-11-24 14:00:00');
	}

	#[Test]
	public function it_should_return_applied_or_stale_from_the_repository(): void
	{
		$productId = UuidMother::create();
		$this->trackProduct($productId);
		$stockItemId = UuidMother::create();
		$update = new UpdateInventoryAvailability($this->service(InventoryAvailabilityRepository::class));
		$state = static fn (string $occurredAt, int $onHand, int $reserved): InventoryStockState => new InventoryStockState(
			$productId,
			$stockItemId,
			$onHand,
			$reserved,
			new DateTimeImmutable($occurredAt),
		);

		self::assertSame(
			ProjectionApplyOutcome::APPLIED,
			$this->connection->transaction(static fn () => $update($state('2026-11-24T12:00:00Z', 10, 3)))
		);
		self::assertSame(
			ProjectionApplyOutcome::STALE,
			$this->connection->transaction(static fn () => $update($state('2026-11-24T11:00:00Z', 4, 0)))
		);
		self::assertSame(
			ProjectionApplyOutcome::STALE,
			$this->connection->transaction(static fn () => $update($state('2026-11-24T12:00:00Z', 5, 0)))
		);
		self::assertSame(
			ProjectionApplyOutcome::APPLIED,
			$this->connection->transaction(static fn () => $update($state('2026-11-24T13:00:00Z', 12, 5)))
		);

		$row = $this->projectionRow($productId);

		self::assertNotNull($row);
		self::assertSame(12, (int) $row->on_hand);
		self::assertSame(5, (int) $row->reserved);
		self::assertSame('2026-11-24 13:00:00', $row->source_occurred_at);
	}

	#[Test]
	public function it_should_log_a_stale_projection_outcome(): void
	{
		$logger = new CollectingLogger();
		$this->app->instance(LoggerInterface::class, $logger);
		$subscriber = $this->service(InventoryStockProjectionSubscriber::class);
		$productId = UuidMother::create();
		$this->process($this->event('2026-11-24T13:00:00Z', 12, 5, $productId));
		$older = $this->event('2026-11-24T12:00:00Z', 10, 3, $productId);

		self::assertSame(InboxProcessingResult::PROCESSED, $this->processor->process($older, $subscriber));

		$records = array_values(array_filter(
			$logger->records(),
			static fn (array $record): bool => $record['message'] === 'orders.inventory_availability.projection.stale'
		));

		self::assertCount(1, $records);
		self::assertSame('info', $records[0]['level']);
		self::assertSame($older->eventId, $records[0]['context']['event_id']);
		self::assertSame($productId, $records[0]['context']['product_id']);
		self::assertSame('2026-11-24T12:00:00Z', $records[0]['context']['source_occurred_at']);
	}

	private function process(IntegrationEventEnvelope $event): InboxProcessingResult
	{
		return $this->processor->process($event, $this->subscriber);
	}

	private function event(
		string $occurredAt,
		int $onHand,
		int $reserved,
		?string $productId = null,
	): IntegrationEventEnvelope {
		$eventId = UuidMother::create();
		$productId ??= UuidMother::create();
		$stockItemId = UuidMother::create();
		$this->trackEvent($eventId);
		$this->trackProduct($productId);

		return IntegrationEventFixture::envelope([
			'eventId' => $eventId,
			'eventName' => 'inventory.stock_added',
			'aggregateId' => $stockItemId,
			'aggregateVersion' => null,
			'occurredAt' => $occurredAt,
			'payload' => [
				'stockItemId' => $stockItemId,
				'productId' => $productId,
				'onHand' => $onHand,
				'reserved' => $reserved,
				'available' => $onHand - $reserved,
			],
		]);
	}

	private function assertProjection(
		IntegrationEventEnvelope $event,
		int $onHand,
		int $reserved,
		string $sourceOccurredAt,
	): void {
		$row = $this->projectionRow($event->payload['productId']);

		self::assertNotNull($row);
		self::assertSame($event->payload['stockItemId'], $row->stock_item_id);
		self::assertSame($onHand, (int) $row->on_hand);
		self::assertSame($reserved, (int) $row->reserved);
		self::assertSame($sourceOccurredAt, $row->source_occurred_at);
	}

	private function assertInboxOutcome(IntegrationEventEnvelope $event, string $outcome): void
	{
		$row = $this->connection->table('orders_inbox')
			->where('event_id', $event->eventId)
			->first();

		self::assertNotNull($row);
		self::assertSame($outcome, $row->outcome);
		self::assertNotNull($row->processed_at);
	}

	private function projectionRow(string $productId): ?object
	{
		return $this->connection->table('orders_inventory_availability')
			->where('product_id', $productId)
			->first();
	}
}
