<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain;

use Manager\Orders\Domain\ValueObject\OrderStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class OrderStatusTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_expose_the_stable_status_values(): void
	{
		self::assertSame('pending', OrderStatus::Pending->value);
		self::assertSame('confirmed', OrderStatus::Confirmed->value);
		self::assertSame('cancelled', OrderStatus::Cancelled->value);
	}

	#[Test]
	public function it_should_have_exactly_three_statuses(): void
	{
		self::assertCount(3, OrderStatus::cases());
	}

	#[Test]
	public function it_should_allow_only_the_approved_transitions(): void
	{
		$allowed = [
			'pending' => ['confirmed', 'cancelled'],
			'confirmed' => ['cancelled'],
			'cancelled' => [],
		];

		foreach (OrderStatus::cases() as $from) {
			foreach (OrderStatus::cases() as $to) {
				self::assertSame(
					in_array($to->value, $allowed[$from->value], true),
					$from->canTransitionTo($to),
					sprintf('Unexpected transition result from <%s> to <%s>.', $from->value, $to->value)
				);
			}
		}
	}
}
