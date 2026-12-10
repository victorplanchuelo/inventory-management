<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Event;

use InvalidArgumentException;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Domain\Bus\Event\DomainEvent;

final class OrderCreatedDomainEvent extends DomainEvent
{
	private readonly OrderId $orderId;
	private readonly OrderLines $lines;

	public function __construct(
		OrderId $orderId,
		OrderLines $lines,
		?string $eventId = null,
		?string $occurredOn = null
	) {
		$this->orderId = $orderId;
		$this->lines = $lines;

		parent::__construct($orderId->value(), $eventId, $occurredOn);
	}

	public static function eventName(): string
	{
		return 'orders.order.created';
	}

	public static function fromPrimitives(
		string $aggregateId,
		array $body,
		string $eventId,
		string $occurredOn
	): self {
		if (!isset($body['orderId'], $body['lines']) || !is_string($body['orderId']) || !is_array($body['lines'])) {
			throw new InvalidArgumentException('The order created event payload is invalid.');
		}

		if ($body['orderId'] !== $aggregateId) {
			throw new InvalidArgumentException('The aggregate ID must match the order ID.');
		}

		return new self(
			new OrderId($aggregateId),
			OrderLines::fromPrimitives(self::validLines($body['lines'])),
			$eventId,
			$occurredOn
		);
	}

	public function orderId(): OrderId
	{
		return $this->orderId;
	}

	public function lines(): OrderLines
	{
		return $this->lines;
	}

	public function toPrimitives(): array
	{
		return [
			'orderId' => $this->orderId->value(),
			'lines' => $this->lines->toPrimitives(),
		];
	}

	/**
	 * @return list<array{productId: string, quantity: int}>
	 */
	private static function validLines(array $lines): array
	{
		foreach ($lines as $line) {
			if (
				!is_array($line)
				|| !isset($line['productId'], $line['quantity'])
				|| !is_string($line['productId'])
				|| !is_int($line['quantity'])
			) {
				throw new InvalidArgumentException('The order created event lines are invalid.');
			}
		}

		/** @var list<array{productId: string, quantity: int}> $lines */
		return $lines;
	}
}
