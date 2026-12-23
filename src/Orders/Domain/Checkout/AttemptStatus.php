<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Checkout;

enum AttemptStatus: string
{
	case AwaitingPayment = 'awaiting_payment';
	case Releasing = 'releasing';
	case Failed = 'failed';
	case Expired = 'expired';
	case Cancelled = 'cancelled';
}
