<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ReservationDeadline
{
	private function __construct(private DateTimeImmutable $value) {}

	public static function fromDateTime(DateTimeImmutable $value): self
	{
		$utc = $value->setTimezone(new DateTimeZone('UTC'));

		if ((int) $utc->format('u') !== 0) {
			throw new InvalidArgumentException(sprintf(
				'The reservation deadline <%s> must not contain microseconds.',
				$value->format('Y-m-d\TH:i:s.uP')
			));
		}

		return new self($utc);
	}

	public static function fromCanonical(string $value): self
	{
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));

		if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
			throw new InvalidArgumentException(sprintf('The reservation deadline <%s> is invalid.', $value));
		}

		return new self($parsed);
	}

	public function toDateTime(): DateTimeImmutable
	{
		return $this->value;
	}

	public function format(): string
	{
		return $this->value->format('Y-m-d\TH:i:s\Z');
	}

	public function isExpiredAt(DateTimeImmutable $now): bool
	{
		return $now >= $this->value;
	}

	public function isBeforeDeadlineAt(DateTimeImmutable $now): bool
	{
		return $now < $this->value;
	}
}
