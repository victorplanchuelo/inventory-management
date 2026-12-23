<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Checkout;

enum ReservationBlocker: string
{
	case Unreachable = 'unreachable';
	case UnknownResult = 'unknown_result';
	case FingerprintConflict = 'fingerprint_conflict';
}
