<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Event;

use InvalidArgumentException;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Domain\Bus\Event\DomainEvent;

final class OrderCancelledDomainEvent extends DomainEvent
{
	private readonly OrderId $orderId;

	public function __construct(OrderId $orderId, ?string $eventId = null, ?string $occurredOn = null)
	{
		$this->orderId = $orderId;

		parent::__construct($orderId->value(), $eventId, $occurredOn);
	}

	public static function eventName(): string
	{
		return 'orders.order.cancelled';
	}

	public static function fromPrimitives(
		string $aggregateId,
		array $body,
		string $eventId,
		string $occurredOn
	): self {
		if (!isset($body['orderId']) || !is_string($body['orderId'])) {
			throw new InvalidArgumentException('The order cancelled event payload is invalid.');
		}

		if ($body['orderId'] !== $aggregateId) {
			throw new InvalidArgumentException('The aggregate ID must match the order ID.');
		}

		return new self(new OrderId($aggregateId), $eventId, $occurredOn);
	}

	public function orderId(): OrderId
	{
		return $this->orderId;
	}

	public function toPrimitives(): array
	{
		return [
			'orderId' => $this->orderId->value(),
		];
	}
}
