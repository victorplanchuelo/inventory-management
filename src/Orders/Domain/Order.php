<?php

declare(strict_types=1);

namespace Manager\Orders\Domain;

use Manager\Orders\Domain\Event\OrderCreatedDomainEvent;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Shared\Domain\Aggregate\AggregateRoot;

final class Order extends AggregateRoot
{
	private function __construct(
		private readonly OrderId $id,
		private readonly OrderLines $lines,
		private readonly OrderStatus $status
	) {}

	public static function create(OrderId $id, OrderLines $lines): self
	{
		$order = new self($id, $lines, OrderStatus::Pending);

		$order->record(new OrderCreatedDomainEvent($id, $lines));

		return $order;
	}

	public static function reconstitute(OrderId $id, OrderLines $lines, OrderStatus $status): self
	{
		return new self($id, $lines, $status);
	}

	public function id(): OrderId
	{
		return $this->id;
	}

	public function lines(): OrderLines
	{
		return $this->lines;
	}

	public function status(): OrderStatus
	{
		return $this->status;
	}
}
