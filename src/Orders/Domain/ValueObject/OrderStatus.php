<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\ValueObject;

enum OrderStatus: string
{
	case Pending = 'pending';
	case Confirmed = 'confirmed';
	case Cancelled = 'cancelled';
}
