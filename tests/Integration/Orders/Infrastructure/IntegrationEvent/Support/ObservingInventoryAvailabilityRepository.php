<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\IntegrationEvent\Support;

use Manager\Orders\Domain\InventoryAvailability\InventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;

final readonly class ObservingInventoryAvailabilityRepository implements InventoryAvailabilityRepository
{
	/**
	 * @param callable(): void $onApply
	 */
	public function __construct(
		private InventoryAvailabilityRepository $decorated,
		private mixed $onApply,
	) {}

	public function findByProductId(string $productId): ?InventoryAvailability
	{
		return $this->decorated->findByProductId($productId);
	}

	public function apply(InventoryAvailability $availability): ProjectionApplyOutcome
	{
		($this->onApply)();

		return $this->decorated->apply($availability);
	}
}
