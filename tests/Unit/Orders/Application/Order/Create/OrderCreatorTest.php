<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Application\Order\Create;

use Manager\Orders\Application\Order\Create\OrderCreator;
use Manager\Orders\Domain\Exception\OrderMustHaveAtLeastOneLineException;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Shared\Application\Transaction\TransactionalSession;
use Manager\Shared\Domain\UuidGenerator;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderCreatorTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_create_a_pending_order_inside_a_single_attempt_transaction(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);
		$uuidGenerator = $this->mockClass(UuidGenerator::class);
		$persistedOrder = null;

		$uuidGenerator->shouldReceive('generate')->once()->andReturn($orderId);
		$session->shouldReceive('execute')
			->once()
			->with(Mockery::on(static fn (mixed $operation): bool => is_callable($operation)), 1)
			->andReturnUsing(static function (callable $operation): void {
				$operation();
			});
		$repository->shouldReceive('add')
			->once()
			->with(Mockery::on(static function (Order $order) use (&$persistedOrder): bool {
				$persistedOrder = $order;

				return true;
			}));

		$creator = new OrderCreator($repository, $session, $uuidGenerator);

		$response = $creator->create([
			['productId' => $productId, 'quantity' => 2],
			['productId' => $productId, 'quantity' => 3],
		]);

		self::assertInstanceOf(Order::class, $persistedOrder);
		self::assertSame($orderId, $persistedOrder->id()->value());
		self::assertSame(OrderStatus::Pending, $persistedOrder->status());
		self::assertSame([
			'id' => $orderId,
			'status' => 'pending',
			'lines' => [['productId' => $productId, 'quantity' => 5]],
		], $response->toArray());
	}

	#[Test]
	public function it_should_not_persist_when_the_domain_rejects_the_lines(): void
	{
		$repository = $this->mockClass(OrderRepository::class);
		$session = $this->mockClass(TransactionalSession::class);
		$uuidGenerator = $this->mockClass(UuidGenerator::class);

		$uuidGenerator->shouldReceive('generate')->once()->andReturn(UuidMother::create());
		$repository->shouldNotReceive('add');
		$session->shouldNotReceive('execute');

		$creator = new OrderCreator($repository, $session, $uuidGenerator);

		$this->expectException(OrderMustHaveAtLeastOneLineException::class);

		$creator->create([]);
	}
}
