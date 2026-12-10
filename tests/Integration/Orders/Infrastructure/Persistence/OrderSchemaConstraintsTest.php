<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\Persistence;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;

final class OrderSchemaConstraintsTest extends OrdersIntegrationTestCase
{
	/** @var list<string> */
	private array $orderIds = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->orderIds = [];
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
	public function it_should_reject_an_unsupported_status(): void
	{
		$this->expectException(QueryException::class);

		$this->insertOrder(UuidMother::create(), 'unknown');
	}

	#[Test]
	public function it_should_reject_a_zero_line_quantity(): void
	{
		$orderId = $this->insertOrder();

		$this->expectException(QueryException::class);

		$this->insertLine($orderId, 0);
	}

	#[Test]
	public function it_should_reject_a_negative_line_quantity(): void
	{
		$orderId = $this->insertOrder();

		$this->expectException(QueryException::class);

		$this->insertLine($orderId, -1);
	}

	#[Test]
	public function it_should_reject_a_line_quantity_above_the_maximum(): void
	{
		$orderId = $this->insertOrder();

		$this->expectException(QueryException::class);

		$this->insertLine($orderId, 1_000_001);
	}

	#[Test]
	public function it_should_reject_a_duplicate_product_line(): void
	{
		$orderId = $this->insertOrder();
		$productId = UuidMother::create();
		$this->insertLine($orderId, 1, $productId, 0);

		$this->expectException(QueryException::class);

		$this->insertLine($orderId, 2, $productId, 1);
	}

	#[Test]
	public function it_should_reject_a_duplicate_line_position(): void
	{
		$orderId = $this->insertOrder();
		$this->insertLine($orderId, 1, UuidMother::create(), 0);

		$this->expectException(QueryException::class);

		$this->insertLine($orderId, 2, UuidMother::create(), 0);
	}

	#[Test]
	public function it_should_reject_a_line_without_an_existing_order(): void
	{
		$this->expectException(QueryException::class);

		$this->insertLine(UuidMother::create(), 1);
	}

	private function insertOrder(?string $orderId = null, string $status = 'pending'): string
	{
		$orderId ??= UuidMother::create();
		$this->orderIds[] = $orderId;
		$now = '2026-12-02 10:00:00';

		$this->connection->table('orders')->insert([
			'id' => $orderId,
			'status' => $status,
			'created_at' => $now,
			'updated_at' => $now,
		]);

		return $orderId;
	}

	private function insertLine(string $orderId, int $quantity, ?string $productId = null, int $position = 0): void
	{
		$now = '2026-12-02 10:00:00';

		$this->connection->table('orders_order_lines')->insert([
			'order_id' => $orderId,
			'product_id' => $productId ?? UuidMother::create(),
			'quantity' => $quantity,
			'position' => $position,
			'created_at' => $now,
			'updated_at' => $now,
		]);
	}
}
