<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order\Cancel;

use Manager\Orders\Application\Order\Cancel\Exception\OrderCancellationRequiresReservationReleaseException;
use Manager\Orders\Application\Order\OrderResponse;
use Manager\Orders\Domain\Exception\OrderNotFoundException;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Domain\ValueObject\OrderStatus;
use Manager\Shared\Application\Transaction\TransactionalSession;

final readonly class OrderCanceller
{
	private const int ATTEMPTS = 1;

	public function __construct(
		private OrderRepository $repository,
		private TransactionalSession $session
	) {}

	public function cancel(string $orderId): OrderResponse
	{
		/** @var OrderResponse $response */
		$response = $this->session->execute(function () use ($orderId): OrderResponse {
			$id = new OrderId($orderId);
			$order = $this->repository->searchForUpdate($id);

			if ($order === null) {
				throw new OrderNotFoundException($id);
			}

			if ($order->status() === OrderStatus::Confirmed) {
				throw new OrderCancellationRequiresReservationReleaseException($id);
			}

			$order->cancel();

			$this->repository->save($order);

			return OrderResponse::fromOrder($order);
		}, self::ATTEMPTS);

		return $response;
	}
}
