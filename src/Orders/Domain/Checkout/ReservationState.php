<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Checkout;

enum ReservationState: string
{
	case None = 'none';
	case Pending = 'pending';
	case Active = 'active';
	case ReleasePending = 'release_pending';
	case Released = 'released';
}
