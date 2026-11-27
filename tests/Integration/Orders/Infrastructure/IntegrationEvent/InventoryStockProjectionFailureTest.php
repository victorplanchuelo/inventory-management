<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\IntegrationEvent;

use DateTimeImmutable;
use DateTimeZone;
use Manager\Orders\Application\InventoryAvailability\Update\Exception\InvalidInventoryStockEvent;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Infrastructure\IntegrationEvent\InventoryStockProjectionSubscriber;
use Manager\Shared\Application\Inbox\Exception\InboxClaimNotVerified;
use Manager\Shared\Application\Inbox\InboxProcessingResult;
use Manager\Shared\Application\Inbox\InboxProcessor;
use Manager\Shared\Application\IntegrationEvent\Exception\PermanentIntegrationEventFailure;
use Manager\Shared\Application\IntegrationEvent\Exception\UnsupportedIntegrationEventVersion;
use Manager\Shared\Application\IntegrationEvent\IntegrationEventEnvelope;
use Manager\Shared\Infrastructure\Bus\Event\RabbitMq\IntegrationEventEnvelopeDeserializer;
use Manager\Shared\Infrastructure\Inbox\MySqlInboxStore;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Integration\Orders\Infrastructure\IntegrationEvent\Support\FailingInventoryAvailabilityRepository;
use Tests\Integration\Orders\Infrastructure\IntegrationEvent\Support\ObservingInventoryAvailabilityRepository;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\IntegrationEvent\IntegrationEventFixture;

final class InventoryStockProjectionFailureTest extends OrdersIntegrationTestCase
{
	private const CONSUMER = 'orders.inventory_availability_projection';

	private InboxProcessor $processor;
	private InventoryStockProjectionSubscriber $subscriber;

	protected function setUp(): void
	{
		parent::setUp();

		$this->processor = $this->service(InboxProcessor::class);
		$this->subscriber = $this->service(InventoryStockProjectionSubscriber::class);
	}

	#[Test]
	public function it_should_dead_letter_an_unsupported_event_version(): void
	{
		$eventId = UuidMother::create();
		$productId = UuidMother::create();
		$stockItemId = UuidMother::create();

		try {
			(new IntegrationEventEnvelopeDeserializer())->deserialize(
				IntegrationEventFixture::json([
					'eventId' => $eventId,
					'eventName' => 'inventory.stock_added',
					'eventVersion' => '2',
					'aggregateType' => 'stock_item',
					'aggregateId' => $stockItemId,
					'aggregateVersion' => null,
					'occurredAt' => '2026-11-24T12:00:00Z',
					'payload' => [
						'stockItemId' => $stockItemId,
						'productId' => $productId,
						'onHand' => 10,
						'reserved' => 3,
						'available' => 7,
					],
				]),
				$this->subscriber
			);
			self::fail('An UnsupportedIntegrationEventVersion was expected.');
		} catch (UnsupportedIntegrationEventVersion $exception) {
			self::assertInstanceOf(PermanentIntegrationEventFailure::class, $exception);
			self::assertSame($eventId, $exception->envelope()->eventId);
		}

		self::assertNull($this->projectionRow($productId));
	}

	#[Test]
	public function it_should_dead_letter_a_malformed_payload(): void
	{
		$event = $this->event(payloadOverrides: ['onHand' => 'ten']);

		try {
			$this->processor->process($event, $this->subscriber);
			self::fail('An InvalidInventoryStockEvent was expected.');
		} catch (InvalidInventoryStockEvent $exception) {
			self::assertInstanceOf(PermanentIntegrationEventFailure::class, $exception);
			self::assertStringContainsString('invalid <onHand> field', $exception->getMessage());
		}

		self::assertNull($this->projectionRow($event->payload['productId']));
		self::assertNull($this->inboxRow($event->eventId));
		self::assertSame(0, $this->connection->transactionLevel());
	}

	#[Test]
	public function it_should_roll_back_the_projection_and_inbox_on_a_projection_write_failure(): void
	{
		$event = $this->event();
		$subscriber = $this->subscriberWith(
			new FailingInventoryAvailabilityRepository($this->service(InventoryAvailabilityRepository::class))
		);

		try {
			$this->processor->process($event, $subscriber);
			self::fail('A projection write failure was expected.');
		} catch (RuntimeException $exception) {
			self::assertSame('projection write failed', $exception->getMessage());
		}

		self::assertNull($this->projectionRow($event->payload['productId']));
		self::assertNull($this->inboxRow($event->eventId));
		self::assertSame(0, $this->connection->transactionLevel());
	}

	#[Test]
	public function it_should_not_mark_the_inbox_record_processed_before_the_projection_write_finishes(): void
	{
		$event = $this->event();
		$observedTransactionLevel = null;
		$observedInboxRow = null;
		$subscriber = $this->subscriberWith(new ObservingInventoryAvailabilityRepository(
			$this->service(InventoryAvailabilityRepository::class),
			function () use (&$observedTransactionLevel, &$observedInboxRow, $event): void {
				$observedTransactionLevel = $this->connection->transactionLevel();
				$observedInboxRow = $this->inboxRow($event->eventId);
			}
		));

		self::assertSame(InboxProcessingResult::PROCESSED, $this->processor->process($event, $subscriber));

		self::assertSame(1, $observedTransactionLevel);
		self::assertNotNull($observedInboxRow);
		self::assertNull($observedInboxRow->processed_at);
		self::assertNull($observedInboxRow->outcome);

		$committedRow = $this->inboxRow($event->eventId);

		self::assertNotNull($committedRow);
		self::assertNotNull($committedRow->processed_at);
		self::assertSame('processed', $committedRow->outcome);
		self::assertNotNull($this->projectionRow($event->payload['productId']));
	}

	#[Test]
	public function it_should_leave_the_projection_unchanged_when_the_inbox_claim_fails(): void
	{
		$event = $this->event();
		$store = new MySqlInboxStore($this->connection, 'orders_inbox');
		self::assertTrue($store->claim($event, self::CONSUMER, new DateTimeImmutable('now', new DateTimeZone('UTC'))));

		try {
			$this->processor->process($event, $this->subscriber);
			self::fail('An InboxClaimNotVerified was expected.');
		} catch (InboxClaimNotVerified $exception) {
			self::assertStringContainsString('is not committed and complete', $exception->getMessage());
		}

		self::assertNull($this->projectionRow($event->payload['productId']));

		$row = $this->inboxRow($event->eventId);

		self::assertNotNull($row);
		self::assertNull($row->processed_at);
		self::assertNull($row->outcome);
		self::assertSame(0, $this->connection->transactionLevel());
	}

	private function subscriberWith(InventoryAvailabilityRepository $repository): InventoryStockProjectionSubscriber
	{
		$this->app->instance(InventoryAvailabilityRepository::class, $repository);

		return $this->app->make(InventoryStockProjectionSubscriber::class);
	}

	/**
	 * @param array<string, mixed> $payloadOverrides
	 * @param array<string, mixed> $envelopeOverrides
	 */
	private function event(array $payloadOverrides = [], array $envelopeOverrides = []): IntegrationEventEnvelope
	{
		$eventId = UuidMother::create();
		$productId = UuidMother::create();
		$stockItemId = UuidMother::create();
		$this->trackEvent($eventId);
		$this->trackProduct($productId);

		return IntegrationEventFixture::envelope(array_merge([
			'eventId' => $eventId,
			'eventName' => 'inventory.stock_added',
			'aggregateId' => $stockItemId,
			'aggregateVersion' => null,
			'occurredAt' => '2026-11-24T12:00:00Z',
			'payload' => array_merge([
				'stockItemId' => $stockItemId,
				'productId' => $productId,
				'onHand' => 10,
				'reserved' => 3,
				'available' => 7,
			], $payloadOverrides),
		], $envelopeOverrides));
	}

	private function projectionRow(string $productId): ?object
	{
		return $this->connection->table('orders_inventory_availability')
			->where('product_id', $productId)
			->first();
	}

	private function inboxRow(string $eventId): ?object
	{
		return $this->connection->table('orders_inbox')
			->where('consumer', self::CONSUMER)
			->where('event_id', $eventId)
			->first();
	}
}
