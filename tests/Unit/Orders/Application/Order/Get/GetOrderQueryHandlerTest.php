<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Application\Order\Get;

use Manager\Orders\Application\Order\Get\GetOrderQuery;
use Manager\Orders\Application\Order\Get\GetOrderQueryHandler;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class GetOrderQueryHandlerTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_return_an_existing_order(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$order = Order::reconstitute(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 3],
			]),
			OrderStatus::Pending
		);
		$repository = $this->mockClass(OrderRepository::class);

		$repository->shouldReceive('search')
			->once()
			->with(Mockery::on(static fn (OrderId $id): bool => $id->value() === $orderId))
			->andReturn($order);

		$handler = new GetOrderQueryHandler($repository);

		$response = $handler(new GetOrderQuery($orderId));

		self::assertNotNull($response);
		self::assertSame([
			'id' => $orderId,
			'status' => 'pending',
			'lines' => [['productId' => $productId, 'quantity' => 3]],
		], $response->toArray());
	}

	#[Test]
	public function it_should_return_null_for_a_missing_order(): void
	{
		$orderId = UuidMother::create();
		$repository = $this->mockClass(OrderRepository::class);

		$repository->shouldReceive('search')
			->once()
			->with(Mockery::on(static fn (OrderId $id): bool => $id->value() === $orderId))
			->andReturnNull();

		$handler = new GetOrderQueryHandler($repository);

		self::assertNull($handler(new GetOrderQuery($orderId)));
	}
}
