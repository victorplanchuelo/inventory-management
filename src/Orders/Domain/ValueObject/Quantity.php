<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\ValueObject;

use Manager\Orders\Domain\Exception\OrderQuantityExceedsMaximumException;
use Manager\Orders\Domain\Exception\OrderQuantityMustBePositiveException;
use Manager\Shared\Domain\ValueObject\IntValueObject;

final class Quantity extends IntValueObject
{
	public const int MAX = 1_000_000;

	public function __construct(int $value)
	{
		if ($value < 1) {
			throw new OrderQuantityMustBePositiveException($value);
		}

		if ($value > self::MAX) {
			throw new OrderQuantityExceedsMaximumException($value);
		}

		parent::__construct($value);
	}
}
