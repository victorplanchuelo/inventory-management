<?php

declare(strict_types=1);

namespace Manager\Orders\Domain;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Manager\Orders\Domain\Exception\OrderMustHaveAtLeastOneLineException;
use Manager\Orders\Domain\Exception\OrderQuantityExceedsMaximumException;
use Manager\Orders\Domain\ValueObject\Quantity;
use Traversable;

/** @implements IteratorAggregate<int, OrderLine> */
final class OrderLines implements Countable, IteratorAggregate
{
	/**
	 * @param list<OrderLine> $lines
	 */
	private function __construct(private readonly array $lines) {}

	public static function create(OrderLine ...$lines): self
	{
		return self::fromOrderLines($lines);
	}

	/**
	 * @param list<array{productId: string, quantity: int}> $lines
	 */
	public static function fromPrimitives(array $lines): self
	{
		return self::fromOrderLines(array_map(
			static fn (array $line): OrderLine => OrderLine::fromPrimitives($line),
			$lines
		));
	}

	/**
	 * @return list<OrderLine>
	 */
	public function all(): array
	{
		return $this->lines;
	}

	/**
	 * @return list<array{productId: string, quantity: int}>
	 */
	public function toPrimitives(): array
	{
		return array_map(static fn (OrderLine $line): array => $line->toPrimitives(), $this->lines);
	}

	public function count(): int
	{
		return count($this->lines);
	}

	/**
	 * @return Traversable<int, OrderLine>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->lines);
	}

	/**
	 * @param list<OrderLine> $lines
	 */
	private static function fromOrderLines(array $lines): self
	{
		if ($lines === []) {
			throw new OrderMustHaveAtLeastOneLineException();
		}

		$consolidated = [];

		foreach ($lines as $line) {
			$productId = $line->productId()->value();
			$existingLine = $consolidated[$productId] ?? null;

			if (!$existingLine instanceof OrderLine) {
				$consolidated[$productId] = $line;

				continue;
			}

			$consolidatedQuantity = $existingLine->quantity()->value() + $line->quantity()->value();

			if ($consolidatedQuantity > Quantity::MAX) {
				throw new OrderQuantityExceedsMaximumException($consolidatedQuantity);
			}

			$consolidated[$productId] = new OrderLine($existingLine->productId(), new Quantity($consolidatedQuantity));
		}

		return new self(array_values($consolidated));
	}
}
