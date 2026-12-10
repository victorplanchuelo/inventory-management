<?php

declare(strict_types=1);

namespace Manager\Orders\Domain;

interface OrderRepository
{
	public function add(Order $order): void;
}
