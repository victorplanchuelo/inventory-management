<?php

declare(strict_types=1);

return [
	'reservation_ttl_minutes' => (int) env('CHECKOUT_RESERVATION_TTL_MINUTES', 15),
	'reservation_lease_seconds' => (int) env('CHECKOUT_RESERVATION_LEASE_SECONDS', 30),
	'inventory_call_timeout_seconds' => (int) env('CHECKOUT_INVENTORY_CALL_TIMEOUT_SECONDS', 10),
	'backoff_seconds' => [1, 5, 15, 60, 300],
	'expiry_sweep_batch_size' => (int) env('CHECKOUT_EXPIRY_SWEEP_BATCH_SIZE', 100),
	'recovery_batch_size' => (int) env('CHECKOUT_RECOVERY_BATCH_SIZE', 100),
	// Fixed Block 01 contract: exactly 24 hours, not freely configurable.
	'idempotency_retention_hours' => 24,
];
