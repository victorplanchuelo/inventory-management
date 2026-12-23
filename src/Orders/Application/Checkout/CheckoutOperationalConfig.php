<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Checkout;

use InvalidArgumentException;

final readonly class CheckoutOperationalConfig
{
	public const DEFAULT_RESERVATION_TTL_MINUTES = 15;
	public const DEFAULT_LEASE_SECONDS = 30;
	public const DEFAULT_INVENTORY_CALL_TIMEOUT_SECONDS = 10;
	public const BACKOFF_SECONDS = [1, 5, 15, 60, 300];
	public const DEFAULT_EXPIRY_SWEEP_BATCH_SIZE = 100;
	public const DEFAULT_RECOVERY_BATCH_SIZE = 100;
	public const IDEMPOTENCY_RETENTION_HOURS = 24;

	/** @var list<int> */
	public array $backoffSeconds;

	public int $idempotencyRetentionHours;

	public function __construct(
		public int $reservationTtlMinutes = self::DEFAULT_RESERVATION_TTL_MINUTES,
		public int $leaseSeconds = self::DEFAULT_LEASE_SECONDS,
		public int $inventoryCallTimeoutSeconds = self::DEFAULT_INVENTORY_CALL_TIMEOUT_SECONDS,
		public int $expirySweepBatchSize = self::DEFAULT_EXPIRY_SWEEP_BATCH_SIZE,
		public int $recoveryBatchSize = self::DEFAULT_RECOVERY_BATCH_SIZE,
	) {
		if (
			$reservationTtlMinutes <= 0
			|| $leaseSeconds <= 0
			|| $inventoryCallTimeoutSeconds <= 0
			|| $expirySweepBatchSize <= 0
			|| $recoveryBatchSize <= 0
		) {
			throw new InvalidArgumentException('Checkout operational values must be positive integers.');
		}

		$this->backoffSeconds = self::BACKOFF_SECONDS;
		$this->idempotencyRetentionHours = self::IDEMPOTENCY_RETENTION_HOURS;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	public static function fromArray(array $config): self
	{
		if (
			array_key_exists('backoff_seconds', $config)
			&& $config['backoff_seconds'] !== self::BACKOFF_SECONDS
		) {
			throw new InvalidArgumentException('The checkout backoff sequence is fixed by contract.');
		}

		if (
			array_key_exists('idempotency_retention_hours', $config)
			&& $config['idempotency_retention_hours'] !== self::IDEMPOTENCY_RETENTION_HOURS
		) {
			throw new InvalidArgumentException('The checkout idempotency retention is fixed at 24 hours.');
		}

		return new self(
			reservationTtlMinutes: self::positiveInt(
				$config,
				'reservation_ttl_minutes',
				self::DEFAULT_RESERVATION_TTL_MINUTES
			),
			leaseSeconds: self::positiveInt($config, 'reservation_lease_seconds', self::DEFAULT_LEASE_SECONDS),
			inventoryCallTimeoutSeconds: self::positiveInt(
				$config,
				'inventory_call_timeout_seconds',
				self::DEFAULT_INVENTORY_CALL_TIMEOUT_SECONDS
			),
			expirySweepBatchSize: self::positiveInt(
				$config,
				'expiry_sweep_batch_size',
				self::DEFAULT_EXPIRY_SWEEP_BATCH_SIZE
			),
			recoveryBatchSize: self::positiveInt($config, 'recovery_batch_size', self::DEFAULT_RECOVERY_BATCH_SIZE),
		);
	}

	public function reservationTtlSeconds(): int
	{
		return $this->reservationTtlMinutes * 60;
	}

	public function idempotencyRetentionSeconds(): int
	{
		return $this->idempotencyRetentionHours * 3600;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private static function positiveInt(array $config, string $key, int $default): int
	{
		if (!array_key_exists($key, $config)) {
			return $default;
		}

		$value = $config[$key];

		if (!is_int($value) || $value <= 0) {
			throw new InvalidArgumentException(sprintf('The checkout config <%s> must be a positive integer.', $key));
		}

		return $value;
	}
}
