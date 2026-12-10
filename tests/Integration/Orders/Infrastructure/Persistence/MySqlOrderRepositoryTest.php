<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use LogicException;
use Manager\Orders\Domain\Exception\OrderAlreadyExistsException;
use Manager\Orders\Domain\Exception\OrderNotFoundException;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderEloquentModel;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Throwable;

final class MySqlOrderRepositoryTest extends OrdersIntegrationTestCase
{
	private OrderRepository $repository;

	/** @var list<string> */
	private array $orderIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->orderIds = [];
		$this->repository = $this->service(OrderRepository::class);
	}

	protected function tearDown(): void
	{
		try {
			if ($this->orderIds !== []) {
				$this->connection->table('orders')->whereIn('id', $this->orderIds)->delete();
			}
		} finally {
			parent::tearDown();
		}
	}

	#[Test]
	public function it_should_insert_an_order_and_its_lines(): void
	{
		$orderId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$order = $this->order($orderId, [
			['productId' => $secondProductId, 'quantity' => 4],
			['productId' => $firstProductId, 'quantity' => 2],
		]);

		$this->repository->add($order);

		$orderRow = $this->connection->table('orders')->where('id', $orderId)->first();
		self::assertNotNull($orderRow);
		self::assertSame('pending', $orderRow->status);

		$lineRows = $this->connection->table('orders_order_lines')
			->where('order_id', $orderId)
			->orderBy('position')
			->get();

		self::assertCount(2, $lineRows);
		self::assertSame([$secondProductId, $firstProductId], $lineRows->pluck('product_id')->all());
		self::assertSame(
			[0, 1],
			$lineRows->pluck('position')->map(static fn (mixed $position): int => (int) $position)->all()
		);
		self::assertGreaterThan(0, (int) $lineRows[0]->id);
		self::assertGreaterThan(0, (int) $lineRows[1]->id);
		self::assertNotSame((int) $lineRows[0]->id, (int) $lineRows[1]->id);
	}

	#[Test]
	public function it_should_read_lines_in_the_persisted_position_order(): void
	{
		$orderId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $secondProductId, 'quantity' => 4],
			['productId' => $firstProductId, 'quantity' => 2],
		]));

		$model = new OrderEloquentModel();
		$model->setConnection($this->connection->getName());
		$persistedOrder = $model->newQuery()->whereKey($orderId)->firstOrFail();

		self::assertSame([$secondProductId, $firstProductId], $persistedOrder->lines->pluck('product_id')->all());
	}

	#[Test]
	public function it_should_persist_one_line_per_consolidated_product(): void
	{
		$orderId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $firstProductId, 'quantity' => 2],
			['productId' => $secondProductId, 'quantity' => 3],
			['productId' => $firstProductId, 'quantity' => 4],
		]));

		$lineRows = $this->connection->table('orders_order_lines')
			->where('order_id', $orderId)
			->orderBy('position')
			->get();

		self::assertCount(2, $lineRows);
		self::assertSame([$firstProductId, $secondProductId], $lineRows->pluck('product_id')->all());
		self::assertSame(
			[6, 3],
			$lineRows->pluck('quantity')->map(static fn (mixed $quantity): int => (int) $quantity)->all()
		);
	}

	#[Test]
	public function it_should_search_an_order_and_preserve_the_position_order(): void
	{
		$orderId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $secondProductId, 'quantity' => 4],
			['productId' => $firstProductId, 'quantity' => 2],
		]));

		$order = $this->repository->search(new OrderId($orderId));

		self::assertNotNull($order);
		self::assertSame($orderId, $order->id()->value());
		self::assertSame('pending', $order->status()->value);
		self::assertSame([
			['productId' => $secondProductId, 'quantity' => 4],
			['productId' => $firstProductId, 'quantity' => 2],
		], $order->lines()->toPrimitives());
	}

	#[Test]
	public function it_should_return_null_when_searching_an_unknown_order(): void
	{
		self::assertNull($this->repository->search(new OrderId(UuidMother::create())));
	}

	#[Test]
	public function it_should_read_an_order_for_update_inside_a_transaction(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $productId, 'quantity' => 2],
		]));

		$order = $this->connection->transaction(
			fn (): ?Order => $this->repository->searchForUpdate(new OrderId($orderId))
		);

		self::assertNotNull($order);
		self::assertSame(OrderStatus::Pending, $order->status());
		self::assertSame([['productId' => $productId, 'quantity' => 2]], $order->lines()->toPrimitives());
	}

	#[Test]
	public function it_should_require_an_active_transaction_for_exclusive_reads(): void
	{
		$this->expectException(LogicException::class);

		$this->repository->searchForUpdate(new OrderId(UuidMother::create()));
	}

	#[Test]
	public function it_should_update_only_the_status_when_saving_an_order(): void
	{
		$orderId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $firstProductId, 'quantity' => 2],
			['productId' => $secondProductId, 'quantity' => 3],
		]));
		$order = $this->repository->search(new OrderId($orderId));
		self::assertNotNull($order);
		$orderRowBefore = $this->connection->table('orders')->where('id', $orderId)->first();
		$lineRowsBefore = $this->connection->table('orders_order_lines')
			->where('order_id', $orderId)
			->orderBy('position')
			->get()
			->all();

		$order->confirm();
		$this->repository->save($order);

		$orderRowAfter = $this->connection->table('orders')->where('id', $orderId)->first();
		$lineRowsAfter = $this->connection->table('orders_order_lines')
			->where('order_id', $orderId)
			->orderBy('position')
			->get()
			->all();

		self::assertNotNull($orderRowBefore);
		self::assertNotNull($orderRowAfter);
		self::assertSame('confirmed', $orderRowAfter->status);
		self::assertSame($orderRowBefore->created_at, $orderRowAfter->created_at);
		self::assertGreaterThanOrEqual($orderRowBefore->updated_at, $orderRowAfter->updated_at);
		self::assertEquals($lineRowsBefore, $lineRowsAfter);
	}

	#[Test]
	public function it_should_save_an_existing_order_without_effective_changes(): void
	{
		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => $productId, 'quantity' => 1],
		]));
		$order = $this->repository->search(new OrderId($orderId));
		self::assertNotNull($order);
		$orderRowBefore = $this->connection->table('orders')->where('id', $orderId)->first();
		self::assertNotNull($orderRowBefore);

		$this->repository->save($order);

		$orderRowAfter = $this->connection->table('orders')->where('id', $orderId)->first();
		self::assertNotNull($orderRowAfter);
		self::assertSame('pending', $orderRowAfter->status);
		self::assertSame($orderRowBefore->updated_at, $orderRowAfter->updated_at);
		$this->assertDatabaseHas('orders_order_lines', [
			'order_id' => $orderId,
			'product_id' => $productId,
			'quantity' => 1,
		]);
	}

	#[Test]
	public function it_should_reject_saving_a_missing_order(): void
	{
		$order = Order::reconstitute(
			new OrderId(UuidMother::create()),
			OrderLines::fromPrimitives([
				['productId' => UuidMother::create(), 'quantity' => 1],
			]),
			OrderStatus::Cancelled
		);

		$this->expectException(OrderNotFoundException::class);

		$this->repository->save($order);
	}

	#[Test]
	public function it_should_reject_a_duplicate_order_identifier(): void
	{
		$orderId = UuidMother::create();
		$this->repository->add($this->order($orderId, [
			['productId' => UuidMother::create(), 'quantity' => 1],
		]));

		$this->expectException(OrderAlreadyExistsException::class);

		$this->repository->add($this->order($orderId, [
			['productId' => UuidMother::create(), 'quantity' => 1],
		]));
	}

	#[Test]
	public function it_should_roll_back_the_order_when_a_line_cannot_be_persisted(): void
	{
		$orderId = UuidMother::create();
		$order = $this->order($orderId, [
			['productId' => UuidMother::create(), 'quantity' => 2],
			['productId' => UuidMother::create(), 'quantity' => 3],
		]);

		$this->expectException(QueryException::class);

		try {
			$this->withFailingLineInsert(fn () => $this->connection->transaction(fn () => $this->repository->add($order)));
		} finally {
			self::assertNull($this->connection->table('orders')->where('id', $orderId)->first());
			self::assertSame(0, $this->connection->table('orders_order_lines')->where('order_id', $orderId)->count());
		}
	}

	#[Test]
	public function it_should_not_mask_a_line_integrity_violation_as_a_duplicate_order(): void
	{
		$orderId = UuidMother::create();
		$order = $this->order($orderId, [
			['productId' => UuidMother::create(), 'quantity' => 2],
		]);
		$thrown = null;

		try {
			$this->withFailingLineInsert(fn () => $this->connection->transaction(fn () => $this->repository->add($order)));
		} catch (Throwable $exception) {
			$thrown = $exception;
		}

		self::assertInstanceOf(QueryException::class, $thrown);
		self::assertNotInstanceOf(OrderAlreadyExistsException::class, $thrown);
		self::assertStringContainsString('orders_order_lines_force_failure', $thrown->getMessage());
		self::assertNull($this->connection->table('orders')->where('id', $orderId)->first());
	}

	#[Test]
	public function it_should_store_utc_timestamps_regardless_of_the_session_time_zone(): void
	{
		$orderId = UuidMother::create();
		$before = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$this->withSessionTimeZone('+05:00', function () use ($orderId): void {
			$this->repository->add($this->order($orderId, [
				['productId' => UuidMother::create(), 'quantity' => 1],
			]));
		});

		$after = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		$orderRow = $this->connection->table('orders')->where('id', $orderId)->first();
		self::assertNotNull($orderRow);
		$createdAt = new DateTimeImmutable((string) $orderRow->created_at, new DateTimeZone('UTC'));

		self::assertGreaterThanOrEqual($before->getTimestamp(), $createdAt->getTimestamp());
		self::assertLessThanOrEqual($after->getTimestamp(), $createdAt->getTimestamp());
	}

	/**
	 * @param callable(): void $operation
	 */
	private function withFailingLineInsert(callable $operation): void
	{
		$this->connection->statement(
			'ALTER TABLE orders_order_lines ADD CONSTRAINT orders_order_lines_force_failure CHECK (quantity < 0)'
		);

		try {
			$operation();
		} finally {
			$this->connection->statement('ALTER TABLE orders_order_lines DROP CHECK orders_order_lines_force_failure');
		}
	}

	/**
	 * @param list<array{productId: string, quantity: int}> $lines
	 */
	private function order(string $orderId, array $lines): Order
	{
		$this->orderIds[] = $orderId;

		return Order::create(new OrderId($orderId), OrderLines::fromPrimitives($lines));
	}
}
