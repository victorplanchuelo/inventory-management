<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Application\Checkout;

use InvalidArgumentException;
use Manager\Orders\Application\Checkout\CheckoutOperationalConfig;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class CheckoutOperationalConfigTest extends OrdersUnitTestCase
{
	#[Test]
	public function it_should_encode_the_approved_operational_defaults(): void
	{
		$config = new CheckoutOperationalConfig();

		self::assertSame(15, $config->reservationTtlMinutes);
		self::assertSame(900, $config->reservationTtlSeconds());
		self::assertSame(30, $config->leaseSeconds);
		self::assertSame(10, $config->inventoryCallTimeoutSeconds);
		self::assertSame([1, 5, 15, 60, 300], $config->backoffSeconds);
		self::assertSame(100, $config->expirySweepBatchSize);
		self::assertSame(100, $config->recoveryBatchSize);
		self::assertSame(24, $config->idempotencyRetentionHours);
		self::assertSame(86400, $config->idempotencyRetentionSeconds());
	}

	#[Test]
	public function it_should_build_from_the_config_contract_with_fixed_retention_and_backoff(): void
	{
		$config = CheckoutOperationalConfig::fromArray([
			'reservation_ttl_minutes' => 20,
			'reservation_lease_seconds' => 45,
			'inventory_call_timeout_seconds' => 5,
			'backoff_seconds' => [1, 5, 15, 60, 300],
			'expiry_sweep_batch_size' => 50,
			'recovery_batch_size' => 75,
			'idempotency_retention_hours' => 24,
		]);

		self::assertSame(20, $config->reservationTtlMinutes);
		self::assertSame(1200, $config->reservationTtlSeconds());
		self::assertSame(45, $config->leaseSeconds);
		self::assertSame(5, $config->inventoryCallTimeoutSeconds);
		self::assertSame([1, 5, 15, 60, 300], $config->backoffSeconds);
		self::assertSame(50, $config->expirySweepBatchSize);
		self::assertSame(75, $config->recoveryBatchSize);
		self::assertSame(24, $config->idempotencyRetentionHours);
	}

	#[Test]
	public function it_should_reject_changes_to_fixed_or_invalid_operational_values(): void
	{
		$invalidConfigs = [
			['idempotency_retention_hours' => 48],
			['idempotency_retention_hours' => 23],
			['backoff_seconds' => [1, 2, 3]],
			['reservation_ttl_minutes' => 0],
			['reservation_lease_seconds' => -1],
			['inventory_call_timeout_seconds' => '10'],
			['expiry_sweep_batch_size' => 0],
			['recovery_batch_size' => -5],
		];

		foreach ($invalidConfigs as $config) {
			try {
				CheckoutOperationalConfig::fromArray($config);
				self::fail('Expected an InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}
}
