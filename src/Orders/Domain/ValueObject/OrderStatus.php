<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\ValueObject;

enum OrderStatus: string
{
	case Pending = 'pending';
	case Confirmed = 'confirmed';
	case Cancelled = 'cancelled';

	public function canTransitionTo(self $status): bool
	{
		return match ($this) {
			self::Pending => $status === self::Confirmed || $status === self::Cancelled,
			self::Confirmed => $status === self::Cancelled,
			self::Cancelled => false,
		};
	}
}
