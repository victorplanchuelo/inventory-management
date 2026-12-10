<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Shared\Domain\DomainError;

final class InvalidOrderTransitionException extends DomainError
{
	public function __construct(
		private readonly OrderId $orderId,
		private readonly OrderStatus $from,
		private readonly OrderStatus $to
	) {
		parent::__construct();
	}

	public function orderId(): OrderId
	{
		return $this->orderId;
	}

	public function from(): OrderStatus
	{
		return $this->from;
	}

	public function to(): OrderStatus
	{
		return $this->to;
	}

	public function errorCode(): string
	{
		return 'invalid_order_transition';
	}

	protected function errorMessage(): string
	{
		return sprintf(
			'The order <%s> cannot transition from <%s> to <%s>.',
			$this->orderId->value(),
			$this->from->value,
			$this->to->value
		);
	}
}
