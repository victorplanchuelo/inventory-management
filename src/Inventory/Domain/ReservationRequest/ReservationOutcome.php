<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

enum ReservationOutcome: string
{
	case RESERVED = 'RESERVED';
	case REJECTED = 'REJECTED';
	case DEADLINE_PASSED = 'DEADLINE_PASSED';
}
