<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import;

use DateTimeImmutable;
use DateTimeZone;

final readonly class InventoryAvailabilitySnapshot
{
	private DateTimeImmutable $generatedAt;

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	public function __construct(
		DateTimeImmutable $generatedAt,
		private array $rows,
	) {
		$this->generatedAt = $generatedAt->setTimezone(new DateTimeZone('UTC'));
	}

	public function generatedAt(): DateTimeImmutable
	{
		return $this->generatedAt;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function rows(): array
	{
		return $this->rows;
	}
}
