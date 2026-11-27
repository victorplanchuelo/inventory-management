<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\InventoryAvailability;

enum ProjectionApplyOutcome: string
{
	case APPLIED = 'applied';
	case STALE = 'stale';
}
