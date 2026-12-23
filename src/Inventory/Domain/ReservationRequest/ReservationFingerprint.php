<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Stringable;

final readonly class ReservationFingerprint implements Stringable
{
	private const VERSION = 1;

	private function __construct(
		private string $canonicalJson,
		private string $value
	) {}

	/**
	 * @param list<array{productId: string, quantity: int, reservationId: string}> $lines
	 */
	public static function fromPrimitives(string $orderId, string $expiresAt, array $lines): self
	{
		$payload = [
			'v' => self::VERSION,
			'orderId' => self::normalizeUuid($orderId, 'orderId'),
			'expiresAt' => self::normalizeTimestamp($expiresAt),
			'lines' => self::normalizeLines($lines),
		];

		$canonicalJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

		return new self($canonicalJson, hash('sha256', $canonicalJson));
	}

	public function canonicalJson(): string
	{
		return $this->canonicalJson;
	}

	public function value(): string
	{
		return $this->value;
	}

	public function equals(self $other): bool
	{
		return $this->value === $other->value && $this->canonicalJson === $other->canonicalJson;
	}

	public function __toString(): string
	{
		return $this->value;
	}

	/**
	 * @param array<mixed> $lines
	 * @return list<array{productId: string, quantity: int, reservationId: string}>
	 */
	private static function normalizeLines(array $lines): array
	{
		if (!array_is_list($lines) || $lines === []) {
			throw new InvalidArgumentException('The reservation fingerprint lines must be a non-empty list.');
		}

		$normalized = [];
		$products = [];

		foreach ($lines as $index => $line) {
			if (!is_array($line)) {
				throw new InvalidArgumentException(sprintf('The reservation fingerprint line <%d> must be an object.', $index));
			}

			$productId = $line['productId'] ?? null;
			$quantity = $line['quantity'] ?? null;
			$reservationId = $line['reservationId'] ?? null;

			if (!is_string($productId) || !is_int($quantity) || $quantity <= 0 || !is_string($reservationId)) {
				throw new InvalidArgumentException(sprintf('The reservation fingerprint line <%d> is invalid.', $index));
			}

			$normalizedProductId = self::normalizeUuid($productId, 'productId');

			if (isset($products[$normalizedProductId])) {
				throw new InvalidArgumentException(
					sprintf('The reservation fingerprint contains duplicated productId <%s>.', $normalizedProductId)
				);
			}

			$products[$normalizedProductId] = true;
			$normalized[] = [
				'productId' => $normalizedProductId,
				'quantity' => $quantity,
				'reservationId' => self::normalizeUuid($reservationId, 'reservationId'),
			];
		}

		usort(
			$normalized,
			static fn (array $left, array $right): int => strcmp($left['productId'], $right['productId'])
		);

		return $normalized;
	}

	private static function normalizeUuid(string $value, string $field): string
	{
		if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) !== 1) {
			throw new InvalidArgumentException(
				sprintf('The reservation fingerprint <%s> value <%s> is not a canonical UUID.', $field, $value)
			);
		}

		return strtolower($value);
	}

	private static function normalizeTimestamp(string $value): string
	{
		$matches = [];

		if (
			preg_match(
				'/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})$/',
				$value,
				$matches
			) !== 1
		) {
			throw new InvalidArgumentException(
				sprintf('The reservation fingerprint expiresAt value <%s> is invalid.', $value)
			);
		}

		$year = (int) $matches[1];
		$month = (int) $matches[2];
		$day = (int) $matches[3];
		$hour = (int) $matches[4];
		$minute = (int) $matches[5];
		$second = (int) $matches[6];
		$fraction = $matches[7];
		$zone = $matches[8];

		if (
			!checkdate($month, $day, $year)
			|| $hour > 23
			|| $minute > 59
			|| $second > 59
			|| ($fraction !== '' && trim($fraction, '0') !== '')
		) {
			throw new InvalidArgumentException(
				sprintf('The reservation fingerprint expiresAt value <%s> is invalid.', $value)
			);
		}

		$offsetSeconds = 0;

		if ($zone !== 'Z') {
			$offsetHours = (int) substr($zone, 1, 2);
			$offsetMinutes = (int) substr($zone, 4, 2);

			if (
				$offsetHours > 14
				|| $offsetMinutes > 59
				|| ($offsetHours === 14 && $offsetMinutes !== 0)
			) {
				throw new InvalidArgumentException(
					sprintf('The reservation fingerprint expiresAt value <%s> is invalid.', $value)
				);
			}

			$sign = $zone[0] === '-' ? -1 : 1;
			$offsetSeconds = $sign * ($offsetHours * 3600 + $offsetMinutes * 60);
		}

		$parsed = DateTimeImmutable::createFromFormat(
			'!Y-m-d H:i:s',
			sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second),
			new DateTimeZone('UTC')
		);

		if ($parsed === false) {
			throw new InvalidArgumentException(
				sprintf('The reservation fingerprint expiresAt value <%s> is invalid.', $value)
			);
		}

		return $parsed->setTimestamp($parsed->getTimestamp() - $offsetSeconds)->format('Y-m-d\TH:i:s\Z');
	}
}
