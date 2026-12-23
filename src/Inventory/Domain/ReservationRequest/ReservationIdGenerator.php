<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid as RamseyUuid;

final class ReservationIdGenerator
{
	public const NAMESPACE_RESERVATION_LINE_V1 = 'c85c4310-f81d-5050-9401-2e06125df7f9';

	public static function generate(string $reservationRequestId, string $productId): string
	{
		$normalizedRequestId = self::normalizeUuid($reservationRequestId, 'reservationRequestId');
		$normalizedProductId = self::normalizeUuid($productId, 'productId');

		$name = sprintf('v1|%s|%s', $normalizedRequestId, $normalizedProductId);

		return RamseyUuid::uuid5(self::NAMESPACE_RESERVATION_LINE_V1, $name)->toString();
	}

	private static function normalizeUuid(string $value, string $field): string
	{
		if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) !== 1) {
			throw new InvalidArgumentException(sprintf(
				'The reservation id <%s> value <%s> is not a canonical UUID.',
				$field,
				$value
			));
		}

		return strtolower($value);
	}
}
