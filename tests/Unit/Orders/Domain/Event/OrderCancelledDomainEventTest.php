<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain\Event;

use Manager\Orders\Domain\Event\OrderCancelledDomainEvent;
use Manager\Orders\Domain\ValueObject\OrderId;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderCancelledDomainEventTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_expose_the_order_payload(): void
	{
		$orderId = UuidMother::create();

		$event = new OrderCancelledDomainEvent(new OrderId($orderId));

		self::assertSame('orders.order.cancelled', $event->eventName());
		self::assertSame($orderId, $event->aggregateId());
		self::assertSame($orderId, $event->orderId()->value());
		self::assertSame(['orderId' => $orderId], $event->toPrimitives());
	}

	#[Test]
	public function it_should_round_trip_through_primitives(): void
	{
		$orderId = UuidMother::create();
		$eventId = UuidMother::create();
		$occurredOn = '2026-12-03T10:00:00+00:00';
		$primitives = ['orderId' => $orderId];

		$event = OrderCancelledDomainEvent::fromPrimitives($orderId, $primitives, $eventId, $occurredOn);

		self::assertSame($primitives, $event->toPrimitives());
		self::assertSame($eventId, $event->eventId());
		self::assertSame($occurredOn, $event->occurredOn());
	}
}
