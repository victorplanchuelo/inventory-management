<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import;

use JsonException;
use Manager\Orders\Application\InventoryAvailability\Import\Exception\InvalidInventoryAvailabilitySnapshot;

final readonly class InventoryAvailabilitySnapshotParser
{
	private const SCHEMA_VERSION = 1;

	public function parse(string $contents): InventoryAvailabilitySnapshot
	{
		try {
			$snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw InvalidInventoryAvailabilitySnapshot::becauseJsonIsInvalid();
		}

		if (!is_array($snapshot)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseJsonIsInvalid();
		}

		$schemaVersion = $this->requiredValue($snapshot, 'schemaVersion');

		if (!is_int($schemaVersion)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseFieldIsInvalid('schemaVersion');
		}

		if ($schemaVersion !== self::SCHEMA_VERSION) {
			throw InvalidInventoryAvailabilitySnapshot::becauseSchemaVersionIsUnsupported($schemaVersion);
		}

		$generatedAt = $this->requiredValue($snapshot, 'generatedAt');

		if (!is_string($generatedAt)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseFieldIsInvalid('generatedAt');
		}

		$parsedGeneratedAt = SnapshotTimestamp::parse($generatedAt, 'generatedAt');

		$rows = $this->requiredValue($snapshot, 'rows');

		if (!is_array($rows) || !array_is_list($rows)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseRowsAreInvalid();
		}

		foreach ($rows as $index => $row) {
			if (!is_array($row)) {
				throw InvalidInventoryAvailabilitySnapshot::becauseRowIsInvalid($index);
			}
		}

		/** @var list<array<string, mixed>> $rows */
		return new InventoryAvailabilitySnapshot($parsedGeneratedAt, $rows);
	}

	/**
	 * @param array<string, mixed> $snapshot
	 */
	private function requiredValue(array $snapshot, string $field): mixed
	{
		if (!array_key_exists($field, $snapshot)) {
			throw InvalidInventoryAvailabilitySnapshot::becauseFieldIsMissing($field);
		}

		return $snapshot[$field];
	}
}
