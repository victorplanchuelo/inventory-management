<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Order\Create;

use Manager\Orders\Application\Order\OrderResponse;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Shared\Application\Transaction\TransactionalSession;
use Manager\Shared\Domain\UuidGenerator;

final readonly class OrderCreator
{
	private const int ATTEMPTS = 1;

	public function __construct(
		private OrderRepository $repository,
		private TransactionalSession $session,
		private UuidGenerator $uuidGenerator
	) {}

	/**
	 * @param list<array{productId: string, quantity: int}> $lines
	 */
	public function create(array $lines): OrderResponse
	{
		$order = Order::create(new OrderId($this->uuidGenerator->generate()), OrderLines::fromPrimitives($lines));

		$this->session->execute(function () use ($order): void {
			$this->repository->add($order);
		}, self::ATTEMPTS);

		return OrderResponse::fromOrder($order);
	}
}
