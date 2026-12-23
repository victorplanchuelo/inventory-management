<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain\Checkout;

use InvalidArgumentException;
use Manager\Orders\Domain\Checkout\AttemptId;
use Manager\Orders\Domain\Checkout\AttemptStatus;
use Manager\Orders\Domain\Checkout\ClosingReason;
use Manager\Orders\Domain\Checkout\ReservationBlocker;
use Manager\Orders\Domain\Checkout\ReservationLineId;
use Manager\Orders\Domain\Checkout\ReservationRequestId;
use Manager\Orders\Domain\Checkout\ReservationState;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class CheckoutContractTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_expose_the_approved_checkout_enum_values(): void
	{
		self::assertSame(
			['awaiting_payment', 'releasing', 'failed', 'expired', 'cancelled'],
			array_map(static fn (AttemptStatus $status): string => $status->value, AttemptStatus::cases())
		);
		self::assertSame(
			['none', 'pending', 'active', 'release_pending', 'released'],
			array_map(static fn (ReservationState $state): string => $state->value, ReservationState::cases())
		);
		self::assertSame(
			['stock_rejected', 'deadline', 'cancelled', 'incident'],
			array_map(static fn (ClosingReason $reason): string => $reason->value, ClosingReason::cases())
		);
		self::assertSame(
			['unreachable', 'unknown_result', 'fingerprint_conflict'],
			array_map(static fn (ReservationBlocker $blocker): string => $blocker->value, ReservationBlocker::cases())
		);
		self::assertNull(ReservationState::tryFrom('confirmed_hold'));
	}

	#[Test]
	public function it_should_validate_and_preserve_checkout_identifier_values(): void
	{
		$uuid = '123e4567-e89b-42d3-a456-426614174000';
		$otherUuid = '123e4567-e89b-42d3-a456-426614174001';

		foreach ([AttemptId::class, ReservationRequestId::class, ReservationLineId::class] as $identifierClass) {
			$identifier = new $identifierClass($uuid);
			$same = new $identifierClass($uuid);
			$other = new $identifierClass($otherUuid);

			self::assertSame($uuid, $identifier->value());
			self::assertSame($uuid, (string) $identifier);
			self::assertTrue($identifier->equals($same));
			self::assertFalse($identifier->equals($other));
			self::assertSame(strtoupper($uuid), (new $identifierClass(strtoupper($uuid)))->value());
		}
	}

	#[Test]
	public function it_should_reject_invalid_checkout_identifier_values(): void
	{
		foreach ([AttemptId::class, ReservationRequestId::class, ReservationLineId::class] as $identifierClass) {
			try {
				new $identifierClass('not-a-uuid');
				self::fail(sprintf('Expected <%s> to reject an invalid UUID.', $identifierClass));
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}
}
