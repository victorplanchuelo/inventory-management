<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Domain\DomainError;

final class OrderAlreadyExistsException extends DomainError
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
		return 'order_already_exists';
	}

	protected function errorMessage(): string
	{
		return sprintf('The order <%s> already exists.', $this->orderId->value());
	}
}
