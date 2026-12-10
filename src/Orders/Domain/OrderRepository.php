<?php

declare(strict_types=1);

namespace Manager\Orders\Domain;

use Manager\Orders\Domain\ValueObject\OrderId;

interface OrderRepository
{
	public function search(OrderId $id): ?Order;

	public function searchForUpdate(OrderId $id): ?Order;

	public function add(Order $order): void;

	public function save(Order $order): void;
}
