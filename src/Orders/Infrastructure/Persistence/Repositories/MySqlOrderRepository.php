<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Manager\Orders\Domain\Exception\OrderAlreadyExistsException;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderEloquentModel;
use Manager\Orders\Infrastructure\Persistence\Eloquent\Models\OrderLineEloquentModel;
use Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper;

final readonly class MySqlOrderRepository implements OrderRepository
{
	public function __construct(
		private Connection $connection,
		private OrderPersistenceMapper $mapper
	) {}

	public function search(OrderId $id): ?Order
	{
		$model = $this->orders()
			->with('lines')
			->whereKey($id->value())
			->first();

		return $model instanceof OrderEloquentModel ? $this->mapper->toDomain($model) : null;
	}

	public function add(Order $order): void
	{
		$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

		try {
			$this->orders()->insert($this->mapper->orderRow($order, $now));
		} catch (QueryException $exception) {
			if ($this->isDuplicateOrderIdViolation($exception)) {
				throw new OrderAlreadyExistsException($order->id());
			}

			throw $exception;
		}

		$lineRows = $this->mapper->lineRows($order, $now);

		if ($lineRows !== []) {
			$this->lines()->insert($lineRows);
		}
	}

	private function isDuplicateOrderIdViolation(QueryException $exception): bool
	{
		// Only the header insert is wrapped by this check, so a MySQL duplicate-entry
		// error on that statement can only be the order identifier primary key.
		$errorInfo = $exception->errorInfo;
		$sqlState = is_array($errorInfo) ? ($errorInfo[0] ?? null) : $exception->getCode();
		$driverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;

		return $sqlState === '23000' && $driverCode === 1062;
	}

	/**
	 * @return Builder<OrderEloquentModel>
	 */
	private function orders(): Builder
	{
		$model = new OrderEloquentModel();
		$model->setConnection($this->connection->getName());

		return $model->newQuery();
	}

	/**
	 * @return Builder<OrderLineEloquentModel>
	 */
	private function lines(): Builder
	{
		$model = new OrderLineEloquentModel();
		$model->setConnection($this->connection->getName());

		return $model->newQuery();
	}
}
