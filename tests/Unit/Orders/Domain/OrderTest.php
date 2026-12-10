<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain;

use Manager\Orders\Domain\Exception\InvalidOrderTransitionException;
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
	public function it_should_confirm_a_pending_order_and_record_the_event(): void
	{
		$order = $this->order(OrderStatus::Pending);

		$order->confirm();

		self::assertSame(OrderStatus::Confirmed, $order->status());
		$events = $order->pullDomainEvents();
		self::assertCount(1, $events);
		self::assertSame('orders.order.confirmed', $events[0]->eventName());
	}

	#[Test]
	public function it_should_cancel_a_pending_order_and_record_the_event(): void
	{
		$order = $this->order(OrderStatus::Pending);

		$order->cancel();

		self::assertSame(OrderStatus::Cancelled, $order->status());
		$events = $order->pullDomainEvents();
		self::assertCount(1, $events);
		self::assertSame('orders.order.cancelled', $events[0]->eventName());
	}

	#[Test]
	public function it_should_cancel_a_confirmed_order(): void
	{
		$order = $this->order(OrderStatus::Confirmed);

		$order->cancel();

		self::assertSame(OrderStatus::Cancelled, $order->status());
		self::assertCount(1, $order->pullDomainEvents());
	}

	#[Test]
	public function it_should_keep_a_cancelled_order_terminal(): void
	{
		$order = $this->order(OrderStatus::Cancelled);

		$this->assertRejectedTransition($order, static fn (Order $order): mixed => $order->cancel(), OrderStatus::Cancelled);
	}

	#[Test]
	public function it_should_reject_confirming_an_already_confirmed_order(): void
	{
		$order = $this->order(OrderStatus::Confirmed);

		$this->assertRejectedTransition($order, static fn (Order $order): mixed => $order->confirm(), OrderStatus::Confirmed);
	}

	#[Test]
	public function it_should_leave_the_state_unchanged_when_a_transition_is_rejected(): void
	{
		$orderId = UuidMother::create();
		$order = Order::reconstitute(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => UuidMother::create(), 'quantity' => 1],
			]),
			OrderStatus::Cancelled
		);

		try {
			$order->cancel();
			self::fail('The cancelled order should not allow a new cancellation.');
		} catch (InvalidOrderTransitionException $exception) {
			self::assertSame($orderId, $exception->orderId()->value());
			self::assertSame(OrderStatus::Cancelled, $exception->from());
			self::assertSame(OrderStatus::Cancelled, $exception->to());
		}

		self::assertSame(OrderStatus::Cancelled, $order->status());
		self::assertSame([], $order->pullDomainEvents());
	}

	#[Test]
	public function it_should_not_expose_a_public_status_setter(): void
	{
		self::assertFalse(method_exists(Order::class, 'setStatus'));
	}

	/**
	 * @param callable(Order): mixed $operation
	 */
	private function assertRejectedTransition(Order $order, callable $operation, OrderStatus $expectedStatus): void
	{
		self::expectException(InvalidOrderTransitionException::class);

		try {
			$operation($order);
		} finally {
			self::assertSame($expectedStatus, $order->status());
			self::assertSame([], $order->pullDomainEvents());
		}
	}

	private function order(OrderStatus $status): Order
	{
		return Order::reconstitute(
			new OrderId(UuidMother::create()),
			OrderLines::fromPrimitives([
				['productId' => UuidMother::create(), 'quantity' => 1],
			]),
			$status
		);
	}
}
