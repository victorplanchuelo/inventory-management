<?php

declare(strict_types=1);

namespace Manager\Inventory\Application\Snapshot;

use DateTimeImmutable;
use DateTimeZone;

final readonly class InventoryStockSnapshotRow
{
	private string $productId;
	private string $stockItemId;
	private int $onHand;
	private int $reserved;
	private DateTimeImmutable $sourceOccurredAt;

	public function __construct(
		string $productId,
		string $stockItemId,
		int $onHand,
		int $reserved,
		DateTimeImmutable $sourceOccurredAt,
	) {
		$this->productId = $productId;
		$this->stockItemId = $stockItemId;
		$this->onHand = $onHand;
		$this->reserved = $reserved;
		$this->sourceOccurredAt = $sourceOccurredAt->setTimezone(new DateTimeZone('UTC'));
	}

	public function productId(): string
	{
		return $this->productId;
	}

	public function stockItemId(): string
	{
		return $this->stockItemId;
	}

	public function onHand(): int
	{
		return $this->onHand;
	}

	public function reserved(): int
	{
		return $this->reserved;
	}

	public function sourceOccurredAt(): DateTimeImmutable
	{
		return $this->sourceOccurredAt;
	}
}
