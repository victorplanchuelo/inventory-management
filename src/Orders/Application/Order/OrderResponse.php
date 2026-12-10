<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order;

use Manager\Orders\Domain\Order;
use Manager\Shared\Domain\Bus\Query\Response;

final readonly class OrderResponse implements Response
{
	/**
	 * @param list<array{productId: string, quantity: int}> $lines
	 */
	public function __construct(
		private string $id,
		private string $status,
		private array $lines
	) {}

	public static function fromOrder(Order $order): self
	{
		return new self($order->id()->value(), $order->status()->value, $order->lines()->toPrimitives());
	}

	public function id(): string
	{
		return $this->id;
	}

	public function status(): string
	{
		return $this->status;
	}

	/**
	 * @return list<array{productId: string, quantity: int}>
	 */
	public function lines(): array
	{
		return $this->lines;
	}

	/**
	 * @return array{id: string, status: string, lines: list<array{productId: string, quantity: int}>}
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'status' => $this->status,
			'lines' => $this->lines,
		];
	}
}
