<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order\Get;

use Manager\Shared\Domain\Bus\Query\Query;

final readonly class GetOrderQuery implements Query
{
	public function __construct(private string $orderId) {}

	public function orderId(): string
	{
		return $this->orderId;
	}
}
