<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Manager\Orders\Application\InventoryAvailability\Import\Exception\InvalidInventoryAvailabilitySnapshot;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;
use Manager\Shared\Application\Transaction\TransactionalSession;
use Manager\Shared\Domain\ValueObject\SimpleUuid;

final readonly class ImportInventoryAvailabilitySnapshot
{
	public function __construct(
		private InventoryAvailabilityRepository $repository,
		private TransactionalSession $session,
	) {}

	public function __invoke(InventoryAvailabilitySnapshot $snapshot): ImportInventoryAvailabilitySnapshotResult
	{
		$validatedRows = $this->validate($snapshot->rows(), $snapshot->generatedAt());
		$updatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		/** @var array{applied: int, stale: int} $counts */
		$counts = $this->session->execute(function () use ($validatedRows, $snapshot, $updatedAt): array {
			$applied = 0;
			$stale = 0;

			foreach ($validatedRows as $row) {
				$outcome = $this->repository->apply(new InventoryAvailability(
					$row['productId'],
					$row['stockItemId'],
					$row['onHand'],
					$row['reserved'],
					$snapshot->generatedAt(),
					$updatedAt,
				));

				if ($outcome === ProjectionApplyOutcome::APPLIED) {
					$applied++;
				} else {
					$stale++;
				}
			}

			return ['applied' => $applied, 'stale' => $stale];
		});

		return new ImportInventoryAvailabilitySnapshotResult(
			count($validatedRows),
			$counts['applied'],
			$counts['stale'],
		);
	}

	/**
	 * @param array<array-key, mixed> $rows
	 * @return list<array{productId: string, stockItemId: string, onHand: int, reserved: int}>
	 */
	private function validate(array $rows, DateTimeImmutable $generatedAt): array
	{
		if (!array_is_list($rows)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowsAreInvalid();
		}

		$validated = [];
		$seenProductIds = [];

		foreach ($rows as $index => $row) {
			if (!is_array($row)) {
				throw InvalidInventoryAvailabilitySnapshot::becauseRowIsInvalid($index);
			}

			$productId = $this->requiredString($row, $index, 'productId');
			$stockItemId = $this->requiredString($row, $index, 'stockItemId');
			$this->assertUuid($productId, $index, 'productId');
			$this->assertUuid($stockItemId, $index, 'stockItemId');

			$onHand = $this->requiredInteger($row, $index, 'onHand');
			$reserved = $this->requiredInteger($row, $index, 'reserved');

			if ($onHand < 0) {
				throw InvalidInventoryAvailabilitySnapshot::becauseQuantityIsNegative($index, 'onHand', $onHand);
			}

			if ($reserved < 0) {
				throw InvalidInventoryAvailabilitySnapshot::becauseQuantityIsNegative($index, 'reserved', $reserved);
			}

			if ($reserved > $onHand) {
				throw InvalidInventoryAvailabilitySnapshot::becauseReservedExceedsOnHand($index, $reserved, $onHand);
			}

			if (isset($seenProductIds[$productId])) {
				throw InvalidInventoryAvailabilitySnapshot::becauseDuplicateProductId($productId);
			}

			$seenProductIds[$productId] = true;

			$sourceOccurredAt = SnapshotTimestamp::parse(
				$this->requiredString($row, $index, 'sourceOccurredAt'),
				sprintf('row <%d> sourceOccurredAt', $index)
			);

			if ($sourceOccurredAt >= $generatedAt) {
				throw InvalidInventoryAvailabilitySnapshot::becauseRowWatermarkIsNotBeforeSnapshotGeneration(
					$index,
					$sourceOccurredAt,
					$generatedAt
				);
			}

			$validated[] = [
				'productId' => $productId,
				'stockItemId' => $stockItemId,
				'onHand' => $onHand,
				'reserved' => $reserved,
			];
		}

		return $validated;
	}

	/**
	 * @param array<array-key, mixed> $row
	 */
	private function requiredString(array $row, int $index, string $field): string
	{
		if (!array_key_exists($field, $row)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowFieldIsMissing($index, $field);
		}

		$value = $row[$field];

		if (!is_string($value) || trim($value) === '') {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowFieldIsInvalid($index, $field);
		}

		return $value;
	}

	/**
	 * @param array<array-key, mixed> $row
	 */
	private function requiredInteger(array $row, int $index, string $field): int
	{
		if (!array_key_exists($field, $row)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowFieldIsMissing($index, $field);
		}

		$value = $row[$field];

		if (!is_int($value)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowFieldIsInvalid($index, $field);
		}

		return $value;
	}

	private function assertUuid(string $value, int $index, string $field): void
	{
		try {
			new SimpleUuid($value);
		} catch (InvalidArgumentException) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowFieldIsInvalid($index, $field);
		}
	}
}
