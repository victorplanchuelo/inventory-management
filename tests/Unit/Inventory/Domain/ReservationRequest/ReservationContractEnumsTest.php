<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory\Domain\ReservationRequest;

use Manager\Inventory\Domain\ReservationRequest\ReleaseReason;
use Manager\Inventory\Domain\ReservationRequest\ReservationLineStatus;
use Manager\Inventory\Domain\ReservationRequest\ReservationOutcome;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Inventory\InventoryUnitTestCase;

final class ReservationContractEnumsTest extends InventoryUnitTestCase
{
	#[Test]
	public function it_should_expose_the_approved_reservation_outcome_values(): void
	{
		self::assertSame(
			['RESERVED', 'REJECTED', 'DEADLINE_PASSED'],
			array_map(static fn (ReservationOutcome $outcome): string => $outcome->value, ReservationOutcome::cases())
		);
	}

	#[Test]
	public function it_should_expose_the_approved_reservation_line_status_values_and_reject_confirmed_hold_in_block_01(): void
	{
		self::assertSame(
			['ACTIVE', 'RELEASED', 'EXPIRED', 'CONFIRMED_HOLD'],
			array_map(static fn (ReservationLineStatus $status): string => $status->value, ReservationLineStatus::cases())
		);
		self::assertFalse(ReservationLineStatus::CONFIRMED_HOLD->isAcceptedAsEvidenceInBlock01());
		self::assertTrue(ReservationLineStatus::ACTIVE->isAcceptedAsEvidenceInBlock01());
		self::assertTrue(ReservationLineStatus::RELEASED->isAcceptedAsEvidenceInBlock01());
		self::assertTrue(ReservationLineStatus::EXPIRED->isAcceptedAsEvidenceInBlock01());
	}

	#[Test]
	public function it_should_expose_the_approved_release_reason_values(): void
	{
		self::assertSame(
			['expired', 'deadline', 'cancelled', 'incident', 'explicit', 'integrity'],
			array_map(static fn (ReleaseReason $reason): string => $reason->value, ReleaseReason::cases())
		);
		self::assertNull(ReleaseReason::tryFrom('unknown'));
	}
}
