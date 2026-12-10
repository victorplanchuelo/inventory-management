<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain;

use Manager\Orders\Domain\Exception\OrderMustHaveAtLeastOneLineException;
use Manager\Orders\Domain\Exception\OrderQuantityExceedsMaximumException;
use Manager\Orders\Domain\Exception\OrderQuantityMustBePositiveException;
use Manager\Orders\Domain\OrderLine;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\ValueObject\ProductId;
use Manager\Orders\Domain\ValueObject\Quantity;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderLinesTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_create_lines_from_primitives(): void
	{
		$productId = UuidMother::create();

		$lines = OrderLines::fromPrimitives([
			['productId' => $productId, 'quantity' => 3],
		]);

		self::assertCount(1, $lines);
		self::assertSame([
			['productId' => $productId, 'quantity' => 3],
		], $lines->toPrimitives());
	}

	#[Test]
	public function it_should_not_allow_direct_construction(): void
	{
		$constructor = (new ReflectionClass(OrderLines::class))->getConstructor();

		self::assertNotNull($constructor);
		self::assertTrue($constructor->isPrivate());
	}

	#[Test]
	public function it_should_reject_an_empty_order(): void
	{
		$this->expectException(OrderMustHaveAtLeastOneLineException::class);

		OrderLines::fromPrimitives([]);
	}

	#[Test]
	public function it_should_reject_a_zero_quantity(): void
	{
		$this->expectException(OrderQuantityMustBePositiveException::class);

		new Quantity(0);
	}

	#[Test]
	public function it_should_reject_a_negative_quantity(): void
	{
		$this->expectException(OrderQuantityMustBePositiveException::class);

		new Quantity(-1);
	}

	#[Test]
	public function it_should_reject_a_quantity_above_the_maximum(): void
	{
		$this->expectException(OrderQuantityExceedsMaximumException::class);

		new Quantity(Quantity::MAX + 1);
	}

	#[Test]
	public function it_should_consolidate_duplicate_product_lines(): void
	{
		$productId = UuidMother::create();

		$lines = OrderLines::fromPrimitives([
			['productId' => $productId, 'quantity' => 2],
			['productId' => $productId, 'quantity' => 3],
		]);

		self::assertCount(1, $lines);
		self::assertSame([
			['productId' => $productId, 'quantity' => 5],
		], $lines->toPrimitives());
	}

	#[Test]
	public function it_should_preserve_the_first_occurrence_order(): void
	{
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();

		$lines = OrderLines::fromPrimitives([
			['productId' => $firstProductId, 'quantity' => 1],
			['productId' => $secondProductId, 'quantity' => 2],
			['productId' => $firstProductId, 'quantity' => 3],
		]);

		self::assertSame([
			['productId' => $firstProductId, 'quantity' => 4],
			['productId' => $secondProductId, 'quantity' => 2],
		], $lines->toPrimitives());
	}

	#[Test]
	public function it_should_reject_a_consolidated_quantity_above_the_maximum(): void
	{
		$productId = UuidMother::create();

		$this->expectException(OrderQuantityExceedsMaximumException::class);

		OrderLines::create(
			new OrderLine(new ProductId($productId), new Quantity(Quantity::MAX)),
			new OrderLine(new ProductId($productId), new Quantity(1))
		);
	}
}
