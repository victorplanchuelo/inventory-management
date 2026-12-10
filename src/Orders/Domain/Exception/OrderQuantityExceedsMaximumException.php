<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Orders\Domain\ValueObject\Quantity;
use Manager\Shared\Domain\DomainError;

final class OrderQuantityExceedsMaximumException extends DomainError
{
	public function __construct(private readonly int $quantity)
	{
		parent::__construct();
	}

	public function quantity(): int
	{
		return $this->quantity;
	}

	public function maximum(): int
	{
		return Quantity::MAX;
	}

	public function errorCode(): string
	{
		return 'order_quantity_exceeds_maximum';
	}

	protected function errorMessage(): string
	{
		return sprintf(
			'The order quantity <%d> exceeds the maximum allowed quantity <%d>.',
			$this->quantity,
			Quantity::MAX
		);
	}
}
