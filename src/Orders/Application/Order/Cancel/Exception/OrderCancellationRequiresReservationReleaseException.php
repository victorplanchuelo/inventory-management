<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order\Cancel\Exception;

use Manager\Orders\Domain\ValueObject\OrderId;
use RuntimeException;

final class OrderCancellationRequiresReservationReleaseException extends RuntimeException
{
	public function __construct(private readonly OrderId $orderId)
	{
		parent::__construct(sprintf(
			'The order <%s> is confirmed and requires the release of its Inventory reservation before cancellation.',
			$orderId->value()
		));
	}

	public function orderId(): OrderId
	{
		return $this->orderId;
	}
}
