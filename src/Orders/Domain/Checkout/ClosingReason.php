<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Checkout;

enum ClosingReason: string
{
	case StockRejected = 'stock_rejected';
	case Deadline = 'deadline';
	case Cancelled = 'cancelled';
	case Incident = 'incident';
}
