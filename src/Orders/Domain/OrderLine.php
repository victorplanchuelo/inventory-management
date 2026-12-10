<?php

declare(strict_types=1);

namespace Manager\Orders\Domain;

use Manager\Orders\Domain\ValueObject\ProductId;
use Manager\Orders\Domain\ValueObject\Quantity;

final readonly class OrderLine
{
	public function __construct(
		private ProductId $productId,
		private Quantity $quantity
	) {}

	/**
	 * @param array{productId: string, quantity: int} $primitives
	 */
	public static function fromPrimitives(array $primitives): self
	{
		return new self(new ProductId($primitives['productId']), new Quantity($primitives['quantity']));
	}

	public function productId(): ProductId
	{
		return $this->productId;
	}

	public function quantity(): Quantity
	{
		return $this->quantity;
	}

	/**
	 * @return array{productId: string, quantity: int}
	 */
	public function toPrimitives(): array
	{
		return [
			'productId' => $this->productId->value(),
			'quantity' => $this->quantity->value(),
		];
	}
}
