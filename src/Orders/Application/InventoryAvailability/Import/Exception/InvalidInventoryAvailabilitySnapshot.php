<?php

declare(strict_types=1);

namespace Manager\Orders\Application\InventoryAvailability\Import\Exception;

use DateTimeImmutable;
use InvalidArgumentException;

final class InvalidInventoryAvailabilitySnapshot extends InvalidArgumentException
{
	public static function becauseJsonIsInvalid(): self
	{
		return new self('The Inventory availability snapshot is not valid JSON.');
	}

	public static function becauseFieldIsMissing(string $field): self
	{
		return new self(sprintf('The Inventory availability snapshot is missing the <%s> field.', $field));
	}

	public static function becauseFieldIsInvalid(string $field): self
	{
		return new self(sprintf('The Inventory availability snapshot contains an invalid <%s> field.', $field));
	}

	public static function becauseSchemaVersionIsUnsupported(int $schemaVersion): self
	{
		return new self(sprintf(
			'Unsupported Inventory availability snapshot schema version <%d>. Supported version is <1>.',
			$schemaVersion
		));
	}

	public static function becauseRowsAreInvalid(): self
	{
		return new self('The Inventory availability snapshot <rows> field must be a list of objects.');
	}

	public static function becauseRowIsInvalid(int $index): self
	{
		return new self(sprintf('The Inventory availability snapshot row <%d> must be an object.', $index));
	}

	public static function becauseRowFieldIsMissing(int $index, string $field): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot row <%d> is missing the <%s> field.',
			$index,
			$field
		));
	}

	public static function becauseRowFieldIsInvalid(int $index, string $field): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot row <%d> contains an invalid <%s> field.',
			$index,
			$field
		));
	}

	public static function becauseQuantityIsNegative(int $index, string $field, int $value): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot row <%d> <%s> quantity <%d> cannot be negative.',
			$index,
			$field,
			$value
		));
	}

	public static function becauseReservedExceedsOnHand(int $index, int $reserved, int $onHand): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot row <%d> reserved quantity <%d> cannot be greater than the on-hand quantity <%d>.',
			$index,
			$reserved,
			$onHand
		));
	}

	public static function becauseDuplicateProductId(string $productId): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot contains the duplicate product identifier <%s>.',
			$productId
		));
	}

	public static function becauseTimestampIsInvalid(string $field): self
	{
		return new self(sprintf(
			'The Inventory availability snapshot <%s> field must use the UTC format <Y-m-d\\TH:i:s\\Z>.',
			$field
		));
	}

	public static function becauseRowWatermarkIsNotBeforeSnapshotGeneration(
		int $index,
		DateTimeImmutable $sourceOccurredAt,
		DateTimeImmutable $generatedAt
	): self {
		return new self(sprintf(
			'The Inventory availability snapshot row <%d> sourceOccurredAt <%s> must be strictly earlier than generatedAt <%s>.',
			$index,
			$sourceOccurredAt->format('Y-m-d\TH:i:s\Z'),
			$generatedAt->format('Y-m-d\TH:i:s\Z')
		));
	}
}
