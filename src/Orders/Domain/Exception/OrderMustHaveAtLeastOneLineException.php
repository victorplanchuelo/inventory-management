<?php

declare(strict_types=1);

namespace Manager\Orders\Domain\Exception;

use Manager\Shared\Domain\DomainError;

final class OrderMustHaveAtLeastOneLineException extends DomainError
{
	public function errorCode(): string
	{
		return 'order_must_have_at_least_one_line';
	}

	protected function errorMessage(): string
	{
		return 'An order must contain at least one line.';
	}
}
