<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

enum ReservationLineStatus: string
{
	case ACTIVE = 'ACTIVE';
	case RELEASED = 'RELEASED';
	case EXPIRED = 'EXPIRED';
	case CONFIRMED_HOLD = 'CONFIRMED_HOLD';

	public function isAcceptedAsEvidenceInBlock01(): bool
	{
		return $this !== self::CONFIRMED_HOLD;
	}
}
