<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain\Event;

use Manager\Orders\Domain\Event\OrderCreatedDomainEvent;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\ValueObject\OrderId;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderCreatedDomainEventTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_expose_the_order_and_lines_payload(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();

		$event = new OrderCreatedDomainEvent(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 2],
			])
		);

		self::assertSame('orders.order.created', $event->eventName());
		self::assertSame($orderId, $event->aggregateId());
		self::assertSame([
			'orderId' => $orderId,
			'lines' => [['productId' => $productId, 'quantity' => 2]],
		], $event->toPrimitives());
	}

	#[Test]
	public function it_should_round_trip_through_primitives(): void
	{
		$orderId = UuidMother::create();
		$eventId = UuidMother::create();
		$occurredOn = '2026-12-02T10:00:00+00:00';
		$primitives = [
			'orderId' => $orderId,
			'lines' => [['productId' => UuidMother::create(), 'quantity' => 3]],
		];

		$event = OrderCreatedDomainEvent::fromPrimitives($orderId, $primitives, $eventId, $occurredOn);

		self::assertSame($primitives, $event->toPrimitives());
		self::assertSame($eventId, $event->eventId());
		self::assertSame($occurredOn, $event->occurredOn());
	}
}
