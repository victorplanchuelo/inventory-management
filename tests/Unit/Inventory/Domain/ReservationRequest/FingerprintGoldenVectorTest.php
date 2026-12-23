<?php

declare(strict_types=1);

namespace Tests\Unit\Inventory\Domain\ReservationRequest;

use InvalidArgumentException;
use Manager\Inventory\Domain\ReservationRequest\ReservationFingerprint;
use Manager\Inventory\Domain\ReservationRequest\ReservationIdGenerator;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Inventory\InventoryUnitTestCase;

final class FingerprintGoldenVectorTest extends InventoryUnitTestCase
{
	private const ORDER_ID = '987fcdeb-51a2-43d7-9012-3456789abcde';
	private const EXPIRES_AT = '2026-12-11T10:15:00Z';
	private const PRODUCT_ID_1 = '6ba7b810-9dad-11d1-80b4-00c04fd430c8';
	private const PRODUCT_ID_2 = '9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab';
	private const RESERVATION_ID_1 = 'd540169e-39e2-5bb0-898e-3e4b2f66b820';
	private const RESERVATION_ID_2 = 'ed3e88a1-ba5e-507a-865b-9693d4f90640';
	private const CANONICAL_JSON = '{"v":1,"orderId":"987fcdeb-51a2-43d7-9012-3456789abcde","expiresAt":"2026-12-11T10:15:00Z","lines":[{"productId":"6ba7b810-9dad-11d1-80b4-00c04fd430c8","quantity":2,"reservationId":"d540169e-39e2-5bb0-898e-3e4b2f66b820"},{"productId":"9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab","quantity":1,"reservationId":"ed3e88a1-ba5e-507a-865b-9693d4f90640"}]}';
	private const GOLDEN_SHA256 = '225325c8dffcb03e465d8f5786ae5a4aafa3eee5e3a3554f541e06ae8e5653f0';

	#[Test]
	public function it_should_produce_the_exact_golden_canonical_bytes_and_sha256(): void
	{
		$fingerprint = $this->goldenFingerprint();

		self::assertSame(self::CANONICAL_JSON, $fingerprint->canonicalJson());
		self::assertSame(343, strlen($fingerprint->canonicalJson()));
		self::assertSame(self::GOLDEN_SHA256, $fingerprint->value());
		self::assertSame(self::GOLDEN_SHA256, (string) $fingerprint);
		self::assertTrue($fingerprint->equals($this->goldenFingerprint()));
	}

	#[Test]
	public function it_should_change_the_fingerprint_when_the_quantity_changes(): void
	{
		$fingerprint = ReservationFingerprint::fromPrimitives(
			self::ORDER_ID,
			self::EXPIRES_AT,
			[
				$this->line(self::PRODUCT_ID_1, 3, self::RESERVATION_ID_1),
				$this->line(self::PRODUCT_ID_2, 1, self::RESERVATION_ID_2),
			]
		);

		self::assertSame('907e880f01148f373f597f7cf07700d1c956a4b4f527d6e7e1cc34d324e8cf07', $fingerprint->value());
		self::assertNotSame(self::GOLDEN_SHA256, $fingerprint->value());
		self::assertFalse($fingerprint->equals($this->goldenFingerprint()));
	}

	#[Test]
	public function it_should_normalize_the_order_of_input_lines(): void
	{
		$fingerprint = ReservationFingerprint::fromPrimitives(
			self::ORDER_ID,
			self::EXPIRES_AT,
			[
				$this->line(self::PRODUCT_ID_2, 1, self::RESERVATION_ID_2),
				$this->line(self::PRODUCT_ID_1, 2, self::RESERVATION_ID_1),
			]
		);

		self::assertSame(self::CANONICAL_JSON, $fingerprint->canonicalJson());
		self::assertSame(self::GOLDEN_SHA256, $fingerprint->value());
	}

	#[Test]
	public function it_should_normalize_uppercase_uuids_to_lowercase(): void
	{
		$fingerprint = ReservationFingerprint::fromPrimitives(
			strtoupper(self::ORDER_ID),
			self::EXPIRES_AT,
			[
				$this->line(strtoupper(self::PRODUCT_ID_1), 2, strtoupper(self::RESERVATION_ID_1)),
				$this->line(strtoupper(self::PRODUCT_ID_2), 1, strtoupper(self::RESERVATION_ID_2)),
			]
		);

		self::assertSame(self::CANONICAL_JSON, $fingerprint->canonicalJson());
		self::assertSame(self::GOLDEN_SHA256, $fingerprint->value());
	}

	#[Test]
	public function it_should_normalize_equivalent_expires_at_representations(): void
	{
		$variants = [
			'2026-12-11T10:15:00.000000Z',
			'2026-12-11T10:15:00+00:00',
			'2026-12-11T10:15:00.000000+00:00',
			'2026-12-11T12:15:00+02:00',
		];

		foreach ($variants as $expiresAt) {
			$fingerprint = ReservationFingerprint::fromPrimitives(self::ORDER_ID, $expiresAt, $this->goldenLines());

			self::assertSame(self::CANONICAL_JSON, $fingerprint->canonicalJson(), $expiresAt);
			self::assertSame(self::GOLDEN_SHA256, $fingerprint->value(), $expiresAt);
		}
	}

	#[Test]
	public function it_should_change_fingerprint_and_reservation_id_when_a_product_changes(): void
	{
		$changedProductId = '6ba7b810-9dad-11d1-80b4-00c04fd430c9';
		$changedReservationId = ReservationIdGenerator::generate(
			'123e4567-e89b-42d3-a456-426614174000',
			$changedProductId
		);

		self::assertNotSame(self::RESERVATION_ID_1, $changedReservationId);

		$fingerprint = ReservationFingerprint::fromPrimitives(
			self::ORDER_ID,
			self::EXPIRES_AT,
			[
				$this->line($changedProductId, 2, $changedReservationId),
				$this->line(self::PRODUCT_ID_2, 1, self::RESERVATION_ID_2),
			]
		);

		self::assertNotSame(self::GOLDEN_SHA256, $fingerprint->value());
		self::assertStringContainsString($changedProductId, $fingerprint->canonicalJson());
		self::assertStringContainsString($changedReservationId, $fingerprint->canonicalJson());
	}

	#[Test]
	public function it_should_reject_invalid_fingerprint_inputs(): void
	{
		$this->assertInvalid(function (): void {
			ReservationFingerprint::fromPrimitives(self::ORDER_ID, '2026-12-11T10:15:00.123456Z', $this->goldenLines());
		});

		$this->assertInvalid(function (): void {
			ReservationFingerprint::fromPrimitives(self::ORDER_ID, 'not-a-timestamp', $this->goldenLines());
		});

		$this->assertInvalid(function (): void {
			ReservationFingerprint::fromPrimitives('not-a-uuid', self::EXPIRES_AT, $this->goldenLines());
		});

		$this->assertInvalid(function (): void {
			ReservationFingerprint::fromPrimitives(
				self::ORDER_ID,
				self::EXPIRES_AT,
				[$this->line(self::PRODUCT_ID_1, 0, self::RESERVATION_ID_1)]
			);
		});
	}

	private function goldenFingerprint(): ReservationFingerprint
	{
		return ReservationFingerprint::fromPrimitives(self::ORDER_ID, self::EXPIRES_AT, $this->goldenLines());
	}

	/**
	 * @return list<array{productId: string, quantity: int, reservationId: string}>
	 */
	private function goldenLines(): array
	{
		return [
			$this->line(self::PRODUCT_ID_1, 2, self::RESERVATION_ID_1),
			$this->line(self::PRODUCT_ID_2, 1, self::RESERVATION_ID_2),
		];
	}

	/**
	 * @return array{productId: string, quantity: int, reservationId: string}
	 */
	private function line(string $productId, int $quantity, string $reservationId): array
	{
		return [
			'productId' => $productId,
			'quantity' => $quantity,
			'reservationId' => $reservationId,
		];
	}

	private function assertInvalid(callable $callback): void
	{
		try {
			$callback();
		} catch (InvalidArgumentException) {
			self::assertTrue(true);

			return;
		}

		self::fail('Expected an InvalidArgumentException.');
	}
}
