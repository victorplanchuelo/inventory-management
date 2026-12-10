<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Mappers;

use DateTimeImmutable;
use DateTimeZone;
use Manager\Orders\Domain\Order;

final readonly class OrderPersistenceMapper
{
	/**
	 * @return array{id: string, status: string, created_at: string, updated_at: string}
	 */
	public function orderRow(Order $order, DateTimeImmutable $now): array
	{
		return [
			'id' => $order->id()->value(),
			'status' => $order->status()->value,
			'created_at' => $this->utcDateTime($now),
			'updated_at' => $this->utcDateTime($now),
		];
	}

	/**
	 * @return list<array{order_id: string, product_id: string, quantity: int, position: int, created_at: string, updated_at: string}>
	 */
	public function lineRows(Order $order, DateTimeImmutable $now): array
	{
		$rows = [];
		$position = 0;

		foreach ($order->lines()->toPrimitives() as $line) {
			$rows[] = [
				'order_id' => $order->id()->value(),
				'product_id' => $line['productId'],
				'quantity' => $line['quantity'],
				'position' => $position,
				'created_at' => $this->utcDateTime($now),
				'updated_at' => $this->utcDateTime($now),
			];

			$position++;
		}

		return $rows;
	}

	private function utcDateTime(DateTimeImmutable $dateTime): string
	{
		return $dateTime
			->setTimezone(new DateTimeZone('UTC'))
			->format('Y-m-d H:i:s');
	}
}
