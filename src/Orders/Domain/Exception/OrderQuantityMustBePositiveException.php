<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Shared\Domain\DomainError;

final class OrderQuantityMustBePositiveException extends DomainError
{
	public function __construct(private readonly int $quantity)
	{
		parent::__construct();
	}

	public function quantity(): int
	{
		return $this->quantity;
	}

	public function errorCode(): string
	{
		return 'order_quantity_must_be_positive';
	}

	protected function errorMessage(): string
	{
		return sprintf('The order quantity <%d> must be strictly positive.', $this->quantity);
	}
}
