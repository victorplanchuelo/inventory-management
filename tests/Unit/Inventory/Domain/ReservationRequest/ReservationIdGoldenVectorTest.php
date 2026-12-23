<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory\Domain\ReservationRequest;

use InvalidArgumentException;
use Manager\Inventory\Domain\ReservationRequest\ReservationIdGenerator;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Inventory\InventoryUnitTestCase;

final class ReservationIdGoldenVectorTest extends InventoryUnitTestCase
{
	private const RESERVATION_REQUEST_ID = '123e4567-e89b-42d3-a456-426614174000';
	private const PRODUCT_ID_1 = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
	private const PRODUCT_ID_2 = '9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab';
	private const RESERVATION_ID_1 = 'd540169e-39e2-5bb0-898e-3e4b2f66b820';
	private const RESERVATION_ID_2 = 'ed3e88a1-ba5e-507a-865b-9693d4f90640';

	#[Test]
	public function it_should_expose_the_literal_namespace(): void
	{
		self::assertSame('c85c4310-f81d-5050-9401-2e06125df7f9', ReservationIdGenerator::NAMESPACE_RESERVATION_LINE_V1);
	}

	#[Test]
	public function it_should_produce_the_golden_reservation_ids(): void
	{
		self::assertSame(
			self::RESERVATION_ID_1,
			ReservationIdGenerator::generate(self::RESERVATION_REQUEST_ID, self::PRODUCT_ID_1)
		);
		self::assertSame(
			self::RESERVATION_ID_2,
			ReservationIdGenerator::generate(self::RESERVATION_REQUEST_ID, self::PRODUCT_ID_2)
		);
	}

	#[Test]
	public function it_should_normalize_uppercase_inputs(): void
	{
		self::assertSame(
			self::RESERVATION_ID_1,
			ReservationIdGenerator::generate(strtoupper(self::RESERVATION_REQUEST_ID), strtoupper(self::PRODUCT_ID_1))
		);
	}

	#[Test]
	public function it_should_change_the_id_when_the_product_changes(): void
	{
		$changed = ReservationIdGenerator::generate(self::RESERVATION_REQUEST_ID, '6ba7b810-9dad-11d1-80b4-00c04fd430c9');

		self::assertNotSame(self::RESERVATION_ID_1, $changed);
	}

	#[Test]
	public function it_should_reject_invalid_uuid_inputs(): void
	{
		$this->expectException(InvalidArgumentException::class);

		ReservationIdGenerator::generate('not-a-uuid', self::PRODUCT_ID_1);
	}
}
