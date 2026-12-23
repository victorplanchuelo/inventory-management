<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Checkout;

use DateTimeImmutable;
use DateTimeZone;

final readonly class ReservationLease
{
	private function __construct(private DateTimeImmutable $until) {}

	public static function fromDateTime(DateTimeImmutable $until): self
	{
		return new self($until->setTimezone(new DateTimeZone('UTC')));
	}

	public function until(): DateTimeImmutable
	{
		return $this->until;
	}

	public function isClaimableAt(DateTimeImmutable $now): bool
	{
		return $this->until < $now;
	}

	public function isValidAt(DateTimeImmutable $now): bool
	{
		return $now <= $this->until;
	}
}
