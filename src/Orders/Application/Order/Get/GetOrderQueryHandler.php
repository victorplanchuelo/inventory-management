<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order\Get;

use Manager\Orders\Application\Order\OrderResponse;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Domain\Bus\Query\QueryHandler;

final readonly class GetOrderQueryHandler implements QueryHandler
{
	public function __construct(private OrderRepository $repository) {}

	public function __invoke(GetOrderQuery $query): ?OrderResponse
	{
		$order = $this->repository->search(new OrderId($query->orderId()));

		return $order === null ? null : OrderResponse::fromOrder($order);
	}
}
