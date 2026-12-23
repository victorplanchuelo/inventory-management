<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory\Domain\ReservationRequest;

use DateTimeImmutable;
use InvalidArgumentException;
use Manager\Inventory\Domain\ReservationRequest\ReservationDeadline;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Inventory\InventoryUnitTestCase;

final class ReservationDeadlineTest extends InventoryUnitTestCase
{
	#[Test]
	public function it_should_treat_the_exact_deadline_instant_as_expired(): void
	{
		$deadline = ReservationDeadline::fromCanonical('2026-12-11T10:15:00Z');
		$before = new DateTimeImmutable('2026-12-11T10:14:59.999999Z');
		$at = new DateTimeImmutable('2026-12-11T10:15:00Z');
		$after = new DateTimeImmutable('2026-12-11T10:15:00.000001Z');

		self::assertFalse($deadline->isExpiredAt($before));
		self::assertTrue($deadline->isBeforeDeadlineAt($before));
		self::assertTrue($deadline->isExpiredAt($at));
		self::assertFalse($deadline->isBeforeDeadlineAt($at));
		self::assertTrue($deadline->isExpiredAt($after));
		self::assertFalse($deadline->isBeforeDeadlineAt($after));
	}

	#[Test]
	public function it_should_compare_deadlines_by_absolute_instant(): void
	{
		$deadline = ReservationDeadline::fromCanonical('2026-12-11T10:15:00Z');

		self::assertFalse($deadline->isExpiredAt(new DateTimeImmutable('2026-12-11T11:14:59+01:00')));
		self::assertTrue($deadline->isExpiredAt(new DateTimeImmutable('2026-12-11T12:15:00+02:00')));
	}

	#[Test]
	public function it_should_accept_whole_second_deadlines_and_convert_them_to_utc(): void
	{
		$deadline = ReservationDeadline::fromDateTime(new DateTimeImmutable('2026-12-11T12:15:00.000000+02:00'));

		self::assertSame('2026-12-11T10:15:00Z', $deadline->format());
		self::assertSame('2026-12-11 10:15:00.000000', $deadline->toDateTime()->format('Y-m-d H:i:s.u'));
		self::assertSame('UTC', $deadline->toDateTime()->getTimezone()->getName());
	}

	#[Test]
	public function it_should_reject_deadlines_with_non_zero_microseconds(): void
	{
		foreach (
			[
				new DateTimeImmutable('2026-12-11T10:15:00.000001Z'),
				new DateTimeImmutable('2026-12-11T12:15:00.987654+02:00'),
			] as $value
		) {
			try {
				ReservationDeadline::fromDateTime($value);
				self::fail('Expected an InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	#[Test]
	public function it_should_reject_non_canonical_deadlines(): void
	{
		foreach (
			['2026-12-11T10:15:00.000000Z', '2026-12-11T10:15:00+00:00', '2026-02-30T10:15:00Z', ] as $value
		) {
			try {
				ReservationDeadline::fromCanonical($value);
				self::fail(sprintf('Expected <%s> to be rejected.', $value));
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	#[Test]
	public function it_should_expose_zero_utc_offset_for_comparisons(): void
	{
		$deadline = ReservationDeadline::fromCanonical('2026-12-11T10:15:00Z');

		self::assertSame(0, $deadline->toDateTime()->getOffset());
	}
}
