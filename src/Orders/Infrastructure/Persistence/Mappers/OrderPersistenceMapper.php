<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Mappers;

use DateTimeImmutable;
use DateTimeZone;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderEloquentModel;

final readonly class OrderPersistenceMapper
{
	public function toDomain(OrderEloquentModel $model): Order
	{
		$lines = [];

		foreach ($model->lines as $line) {
			$lines[] = [
				'productId' => $line->product_id,
				'quantity' => $line->quantity,
			];
		}

		return Order::reconstitute(
			new OrderId($model->id),
			OrderLines::fromPrimitives($lines),
			OrderStatus::from($model->status)
		);
	}

	/**
	 * @return array{status: string, updated_at: string}
	 */
	public function statusRow(Order $order, DateTimeImmutable $now): array
	{
		return [
			'status' => $order->status()->value,
			'updated_at' => $this->utcDateTime($now),
		];
	}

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
