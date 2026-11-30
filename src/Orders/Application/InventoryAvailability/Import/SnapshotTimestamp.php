<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import;

use DateTimeImmutable;
use DateTimeZone;
use Manager\Orders\Application\InventoryAvailability\Import\Exception\InvalidInventoryAvailabilitySnapshot;

final class SnapshotTimestamp
{
	public const FORMAT = 'Y-m-d\TH:i:s\Z';

	public static function parse(string $value, string $field): DateTimeImmutable
	{
		$parsed = DateTimeImmutable::createFromFormat(self::FORMAT, $value, new DateTimeZone('UTC'));

		if ($parsed === false || $parsed->format(self::FORMAT) !== $value) {
			throw InvalidInventoryAvailabilitySnapshot::becauseTimestampIsInvalid($field);
		}

		return $parsed;
	}
}
