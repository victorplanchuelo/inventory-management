<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Domain\DomainError;

final class OrderNotFoundException extends DomainError
{
	public function __construct(private readonly OrderId $orderId)
	{
		parent::__construct();
	}

	public function orderId(): OrderId
	{
		return $this->orderId;
	}

	public function errorCode(): string
	{
		return 'order_not_found';
	}

	protected function errorMessage(): string
	{
		return sprintf('The order <%s> does not exist.', $this->orderId->value());
	}
}
