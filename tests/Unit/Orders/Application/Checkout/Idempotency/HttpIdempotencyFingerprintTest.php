<?php

declare(strict_types=1);

namespace Tests\Unit\Orders\Application\Checkout\Idempotency;

use InvalidArgumentException;
use Manager\Orders\Application\Checkout\Idempotency\HttpIdempotencyFingerprint;
use Manager\Orders\Domain\Checkout\ReservationFingerprint;
use PHPUnit\Framework\Attributes\Test;
use Tests\Unit\Orders\OrdersUnitTestCase;

final class HttpIdempotencyFingerprintTest extends OrdersUnitTestCase
{
	private const GOLDEN_SHA256 = '63f9873366f1ef260327f3e74ec533acffd475adf76a0fdb0823bc2ee5eb6d78';

	#[Test]
	public function it_should_match_the_literal_http_idempotency_golden_vector(): void
	{
		$fingerprint = HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout');

		self::assertSame("POST\n/orders/{orderId}/checkout\n{}", $fingerprint->canonicalRequest());
		self::assertSame(self::GOLDEN_SHA256, $fingerprint->value());
		self::assertSame(self::GOLDEN_SHA256, (string) $fingerprint);
		self::assertTrue(
			$fingerprint->equals(HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '{}'))
		);
	}

	#[Test]
	public function it_should_normalize_empty_and_empty_object_bodies_equivalently(): void
	{
		$empty = HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '');
		$emptyObject = HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '{ }');
		$emptyArray = HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '[]');

		self::assertTrue($empty->equals($emptyObject));
		self::assertFalse($empty->equals($emptyArray));
		self::assertSame('{}', HttpIdempotencyFingerprint::canonicalBody(''));
		self::assertSame('{}', HttpIdempotencyFingerprint::canonicalBody('{}'));
		self::assertSame('[]', HttpIdempotencyFingerprint::canonicalBody('[]'));
	}

	#[Test]
	public function it_should_reject_whitespace_only_bodies_as_invalid_json(): void
	{
		foreach ([' ', "\n", " \n\t "] as $body) {
			try {
				HttpIdempotencyFingerprint::canonicalBody($body);
				self::fail('Expected an InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}

			try {
				HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', $body);
				self::fail('Expected an InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	#[Test]
	public function it_should_sort_object_keys_by_utf8_bytes_recursively(): void
	{
		self::assertSame(
			'{"a":{"y":3,"z":2},"b":1}',
			HttpIdempotencyFingerprint::canonicalBody('{"b":1,"a":{"z":2,"y":3}}')
		);
		self::assertSame('{"z":"2","é":"1"}', HttpIdempotencyFingerprint::canonicalBody('{"é":"1","z":"2"}'));
	}

	#[Test]
	public function it_should_preserve_array_order(): void
	{
		self::assertSame('{"a":1,"items":[3,2,1]}', HttpIdempotencyFingerprint::canonicalBody('{"items":[3,2,1],"a":1}'));
		self::assertSame('{"items":[1,2,3]}', HttpIdempotencyFingerprint::canonicalBody('{"items":[1,2,3]}'));
		self::assertNotSame(
			HttpIdempotencyFingerprint::canonicalBody('{"items":[1,2,3]}'),
			HttpIdempotencyFingerprint::canonicalBody('{"items":[3,2,1]}')
		);
	}

	#[Test]
	public function it_should_leave_slashes_and_unicode_unescaped(): void
	{
		$canonical = HttpIdempotencyFingerprint::canonicalBody(
			'{"path":"/orders/123","link":"https://example.com/a/b","saludo":"hola niño 😀"}'
		);

		self::assertSame(
			'{"link":"https://example.com/a/b","path":"/orders/123","saludo":"hola niño 😀"}',
			$canonical
		);
		self::assertStringNotContainsString('\\/', $canonical);
		self::assertStringNotContainsString('\\u', $canonical);
	}

	#[Test]
	public function it_should_be_independent_from_the_reservation_fingerprint(): void
	{
		$httpFingerprint = HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '{}');
		$reservationFingerprint = ReservationFingerprint::fromPrimitives(
			'987fcdeb-51a2-43d7-9012-3456789abcde',
			'2026-12-11T10:15:00Z',
			[
				[
					'productId' => '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
					'quantity' => 2,
					'reservationId' => 'd540169e-39e2-5bb0-898e-3e4b2f66b820',
				],
				[
					'productId' => '9f1c2d3e-4a5b-4c6d-8e7f-0123456789ab',
					'quantity' => 1,
					'reservationId' => 'ed3e88a1-ba5e-507a-865b-9693d4f90640',
				],
			]
		);

		self::assertSame(self::GOLDEN_SHA256, $httpFingerprint->value());
		self::assertNotSame($reservationFingerprint->value(), $httpFingerprint->value());
		self::assertStringNotContainsString('"lines"', $httpFingerprint->canonicalRequest());
		self::assertStringNotContainsString('"orderId"', $httpFingerprint->canonicalRequest());
	}

	#[Test]
	public function it_should_reject_invalid_http_fingerprint_inputs(): void
	{
		$invalidCalls = [
			static fn () => HttpIdempotencyFingerprint::fromRequest('', '/orders/{orderId}/checkout'),
			static fn () => HttpIdempotencyFingerprint::fromRequest('   ', '/orders/{orderId}/checkout'),
			static fn () => HttpIdempotencyFingerprint::fromRequest('POST', ''),
			static fn () => HttpIdempotencyFingerprint::fromRequest('POST', '/orders/{orderId}/checkout', '{'),
		];

		foreach ($invalidCalls as $call) {
			try {
				$call();
				self::fail('Expected an InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}
}
