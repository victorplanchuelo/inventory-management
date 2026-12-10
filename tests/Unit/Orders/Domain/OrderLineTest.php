<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain;

use Manager\Orders\Domain\OrderLine;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderLineTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_round_trip_through_primitives(): void
	{
		$productId = UuidMother::create();

		$line = OrderLine::fromPrimitives([
			'productId' => $productId,
			'quantity' => 4,
		]);

		self::assertSame($productId, $line->productId()->value());
		self::assertSame(4, $line->quantity()->value());
		self::assertSame([
			'productId' => $productId,
			'quantity' => 4,
		], $line->toPrimitives());
	}
}
