<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain;

use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_create_a_pending_order(): void
	{
		$order = Order::create(
			new OrderId(UuidMother::create()),
			OrderLines::fromPrimitives([
				['productId' => UuidMother::create(), 'quantity' => 2],
			])
		);

		self::assertSame(OrderStatus::Pending, $order->status());
	}

	#[Test]
	public function it_should_record_the_order_created_event(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();

		$order = Order::create(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 2],
			])
		);

		$events = $order->pullDomainEvents();

		self::assertCount(1, $events);
		self::assertSame('orders.order.created', $events[0]->eventName());
		self::assertSame($orderId, $events[0]->aggregateId());
		self::assertSame([
			'orderId' => $orderId,
			'lines' => [['productId' => $productId, 'quantity' => 2]],
		], $events[0]->toPrimitives());
		self::assertSame([], $order->pullDomainEvents());
	}

	#[Test]
	public function it_should_reconstitute_an_order_without_recording_events(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();

		$order = Order::reconstitute(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 5],
			]),
			OrderStatus::Confirmed
		);

		self::assertSame($orderId, $order->id()->value());
		self::assertSame(OrderStatus::Confirmed, $order->status());
		self::assertSame([
			['productId' => $productId, 'quantity' => 5],
		], $order->lines()->toPrimitives());
		self::assertSame([], $order->pullDomainEvents());
	}

	#[Test]
	public function it_should_not_expose_a_public_status_setter(): void
	{
		self::assertFalse(method_exists(Order::class, 'setStatus'));
	}
}
