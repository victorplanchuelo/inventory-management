<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Domain\Checkout;

use DateTimeImmutable;
use Manager\Orders\Domain\Checkout\ReservationLease;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class ReservationLeaseTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_keep_the_lease_valid_at_the_exact_expiry_instant(): void
	{
		$lease = ReservationLease::fromDateTime(new DateTimeImmutable('2026-12-11T10:15:30Z'));
		$before = new DateTimeImmutable('2026-12-11T10:15:29.999999Z');
		$at = new DateTimeImmutable('2026-12-11T10:15:30Z');
		$after = new DateTimeImmutable('2026-12-11T10:15:30.000001Z');

		self::assertTrue($lease->isValidAt($before));
		self::assertFalse($lease->isClaimableAt($before));
		self::assertTrue($lease->isValidAt($at));
		self::assertFalse($lease->isClaimableAt($at));
		self::assertFalse($lease->isValidAt($after));
		self::assertTrue($lease->isClaimableAt($after));
	}

	#[Test]
	public function it_should_compare_leases_by_absolute_instant(): void
	{
		$lease = ReservationLease::fromDateTime(new DateTimeImmutable('2026-12-11T10:15:30Z'));

		self::assertTrue($lease->isValidAt(new DateTimeImmutable('2026-12-11T12:15:30+02:00')));
		self::assertFalse($lease->isClaimableAt(new DateTimeImmutable('2026-12-11T12:15:30+02:00')));
		self::assertTrue($lease->isClaimableAt(new DateTimeImmutable('2026-12-11T11:15:31+01:00')));
	}

	#[Test]
	public function it_should_preserve_microseconds_at_the_exact_lease_boundary(): void
	{
		$lease = ReservationLease::fromDateTime(new DateTimeImmutable('2026-12-11T10:15:30.500000Z'));
		$before = new DateTimeImmutable('2026-12-11T10:15:30.499999Z');
		$at = new DateTimeImmutable('2026-12-11T10:15:30.500000Z');
		$after = new DateTimeImmutable('2026-12-11T10:15:30.500001Z');

		self::assertTrue($lease->isValidAt($before));
		self::assertFalse($lease->isClaimableAt($before));
		self::assertTrue($lease->isValidAt($at));
		self::assertFalse($lease->isClaimableAt($at));
		self::assertFalse($lease->isValidAt($after));
		self::assertTrue($lease->isClaimableAt($after));
	}

	#[Test]
	public function it_should_normalize_the_lease_until_instant_to_utc_preserving_precision(): void
	{
		$lease = ReservationLease::fromDateTime(new DateTimeImmutable('2026-12-11T12:15:30.987654+02:00'));

		self::assertSame('2026-12-11 10:15:30.987654', $lease->until()->format('Y-m-d H:i:s.u'));
		self::assertSame('UTC', $lease->until()->getTimezone()->getName());
	}
}
