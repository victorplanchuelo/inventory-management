<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Application\Order\Cancel;

use Manager\Orders\Application\Order\Cancel\Exception\OrderCancellationRequiresReservationReleaseException;
use Manager\Orders\Application\Order\Cancel\OrderCanceller;
use Manager\Orders\Domain\Exception\InvalidOrderTransitionException;
use Manager\Orders\Domain\Exception\OrderNotFoundException;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Shared\Application\Transaction\TransactionalSession;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderCancellerTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_cancel_a_pending_order_inside_a_single_attempt_transaction(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$order = $this->order($orderId, $productId, OrderStatus::Pending);
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);
		$persistedOrder = null;

		$repository->shouldReceive('searchForUpdate')
			->once()
			->with(Mockery::on(static fn (OrderId $id): bool => $id->value() === $orderId))
			->andReturn($order);
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andReturnUsing(static function (callable $operation): mixed {
				return $operation();
			});
		$repository->shouldReceive('save')
			->once()
			->with(Mockery::on(static function (Order $order) use (&$persistedOrder): bool {
				$persistedOrder = $order;

				return true;
			}));

		$canceller = new OrderCanceller($repository, $session);

		$response = $canceller->cancel($orderId);

		self::assertInstanceOf(Order::class, $persistedOrder);
		self::assertSame(OrderStatus::Cancelled, $persistedOrder->status());
		self::assertSame([
			'id' => $orderId,
			'status' => 'cancelled',
			'lines' => [['productId' => $productId, 'quantity' => 2]],
		], $response->toArray());
	}

	#[Test]
	public function it_should_reject_a_confirmed_order_without_saving(): void
	{
		$orderId = UuidMother::create();
		$order = $this->order($orderId, UuidMother::create(), OrderStatus::Confirmed);
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);

		$repository->shouldReceive('searchForUpdate')->once()->andReturn($order);
		$repository->shouldNotReceive('save');
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andReturnUsing(static function (callable $operation): mixed {
				return $operation();
			});

		$canceller = new OrderCanceller($repository, $session);

		$this->expectException(OrderCancellationRequiresReservationReleaseException::class);

		$canceller->cancel($orderId);
	}

	#[Test]
	public function it_should_reject_a_cancelled_order_without_a_second_effect(): void
	{
		$orderId = UuidMother::create();
		$order = $this->order($orderId, UuidMother::create(), OrderStatus::Cancelled);
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);

		$repository->shouldReceive('searchForUpdate')->once()->andReturn($order);
		$repository->shouldNotReceive('save');
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andReturnUsing(static function (callable $operation): mixed {
				return $operation();
			});

		$canceller = new OrderCanceller($repository, $session);

		$this->expectException(InvalidOrderTransitionException::class);

		$canceller->cancel($orderId);
	}

	#[Test]
	public function it_should_reject_an_unknown_order(): void
	{
		$orderId = UuidMother::create();
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);

		$repository->shouldReceive('searchForUpdate')->once()->andReturnNull();
		$repository->shouldNotReceive('save');
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andReturnUsing(static function (callable $operation): mixed {
				return $operation();
			});

		$canceller = new OrderCanceller($repository, $session);

		$this->expectException(OrderNotFoundException::class);

		$canceller->cancel($orderId);
	}

	#[Test]
	public function it_should_propagate_a_transaction_failure_without_a_repeated_effect(): void
	{
		$orderId = UuidMother::create();
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);

		$repository->shouldNotReceive('searchForUpdate');
		$repository->shouldNotReceive('save');
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andThrow(new RuntimeException('The transaction failed.'));

		$canceller = new OrderCanceller($repository, $session);

		$this->expectException(RuntimeException::class);

		$canceller->cancel($orderId);
	}

	private function order(string $orderId, string $productId, OrderStatus $status): Order
	{
		return Order::reconstitute(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 2],
			]),
			$status
		);
	}
}
