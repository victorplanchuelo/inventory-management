<?php

declare(strict_types=1);

namespace Manager\Inventory\Domain\ReservationRequest;

enum ReleaseReason: string
{
	case EXPIRED = 'expired';
	case DEADLINE = 'deadline';
	case CANCELLED = 'cancelled';
	case INCIDENT = 'incident';
	case EXPLICIT = 'explicit';
	case INTEGRITY = 'integrity';
}
