<?php

declare(strict_types=1);

namespace Manager\Orders\Application\Checkout\Idempotency;

use InvalidArgumentException;
use JsonException;
use stdClass;
use Stringable;

final readonly class HttpIdempotencyFingerprint implements Stringable
{
	private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

	private function __construct(
		private string $canonicalRequest,
		private string $value
	) {}

	public static function fromRequest(string $method, string $normalizedRoute, string $body = ''): self
	{
		if (trim($method) === '') {
			throw new InvalidArgumentException('The HTTP idempotency method must not be empty.');
		}

		if (trim($normalizedRoute) === '') {
			throw new InvalidArgumentException('The HTTP idempotency normalized route must not be empty.');
		}

		$canonicalRequest = $method
			. "\n"
			. $normalizedRoute
			. "\n"
			. self::canonicalBody($body);

		return new self($canonicalRequest, hash('sha256', $canonicalRequest));
	}

	public static function canonicalBody(string $body): string
	{
		if ($body === '') {
			return '{}';
		}

		try {
			$decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $exception) {
			throw new InvalidArgumentException('The HTTP idempotency body is not valid JSON.', 0, $exception);
		}

		return self::encode($decoded);
	}

	public function canonicalRequest(): string
	{
		return $this->canonicalRequest;
	}

	public function value(): string
	{
		return $this->value;
	}

	public function equals(self $other): bool
	{
		return $this->value === $other->value && $this->canonicalRequest === $other->canonicalRequest;
	}

	public function __toString(): string
	{
		return $this->value;
	}

	private static function encode(mixed $value): string
	{
		if ($value instanceof stdClass) {
			$properties = get_object_vars($value);
			uksort(
				$properties,
				static fn (int | string $left, int | string $right): int => strcmp((string) $left, (string) $right)
			);

			$encoded = [];

			foreach ($properties as $key => $property) {
				$encoded[] = json_encode((string) $key, self::JSON_FLAGS) . ':' . self::encode($property);
			}

			return '{' . implode(',', $encoded) . '}';
		}

		if (is_array($value)) {
			return '[' . implode(',', array_map(static fn (mixed $item): string => self::encode($item), $value)) . ']';
		}

		return json_encode($value, self::JSON_FLAGS);
	}
}
