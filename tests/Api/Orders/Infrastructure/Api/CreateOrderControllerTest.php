<?php

declare(strict_types=1);

namespace Tests\Api\Orders\Infrastructure\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Manager\Orders\Domain\ValueObject\Quantity;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\TestCase;

final class CreateOrderControllerTest extends TestCase
{
	use RefreshDatabase;

	#[Test]
	public function it_should_create_a_pending_order(): void
	{
		$productId = UuidMother::create();

		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => $productId, 'quantity' => 2],
			],
		]);

		$response->assertCreated();
		$body = $response->json();
		self::assertIsArray($body);
		self::assertIsString($body['id']);
		self::assertSame('pending', $body['status']);
		self::assertSame([['productId' => $productId, 'quantity' => 2]], $body['lines']);
		$response->assertHeader('Location', '/orders/' . $body['id']);
		$this->assertDatabaseHas('orders', [
			'id' => $body['id'],
			'status' => 'pending',
		]);
		$this->assertDatabaseHas('orders_order_lines', [
			'order_id' => $body['id'],
			'product_id' => $productId,
			'quantity' => 2,
		]);
	}

	#[Test]
	public function it_should_consolidate_duplicate_product_lines_in_the_response(): void
	{
		$productId = UuidMother::create();
		$otherProductId = UuidMother::create();

		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => $productId, 'quantity' => 2],
				['productId' => $otherProductId, 'quantity' => 4],
				['productId' => $productId, 'quantity' => 3],
			],
		]);

		$response->assertCreated();
		self::assertSame([
			['productId' => $productId, 'quantity' => 5],
			['productId' => $otherProductId, 'quantity' => 4],
		], $response->json('lines'));
		$this->assertDatabaseCount('orders_order_lines', 2);
	}

	#[Test]
	public function it_should_reject_an_empty_order(): void
	{
		$response = $this->postJson('/orders', ['lines' => []]);

		$this->assertValidationProblem($response);
		$this->assertDatabaseCount('orders', 0);
	}

	#[Test]
	public function it_should_reject_a_missing_lines_field(): void
	{
		$response = $this->postJson('/orders', []);

		$this->assertValidationProblem($response);
	}

	#[Test]
	public function it_should_reject_a_malformed_product_identifier(): void
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => 'not-a-uuid', 'quantity' => 1],
			],
		]);

		$this->assertValidationProblem($response);
	}

	#[Test]
	public function it_should_reject_a_zero_quantity(): void
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => 0],
			],
		]);

		$this->assertValidationProblem($response);
	}

	#[Test]
	public function it_should_reject_a_negative_quantity(): void
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => -1],
			],
		]);

		$this->assertValidationProblem($response);
	}

	#[Test]
	public function it_should_reject_a_quantity_above_the_maximum(): void
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => Quantity::MAX + 1],
			],
		]);

		$this->assertQuantityExceedsMaximumProblem($response, Quantity::MAX + 1);
		$this->assertDatabaseCount('orders', 0);
	}

	#[Test]
	public function it_should_reject_a_consolidated_quantity_above_the_maximum(): void
	{
		$productId = UuidMother::create();

		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => $productId, 'quantity' => Quantity::MAX],
				['productId' => $productId, 'quantity' => 1],
			],
		]);

		$this->assertQuantityExceedsMaximumProblem($response, Quantity::MAX + 1);
		$this->assertDatabaseCount('orders', 0);
		$this->assertDatabaseCount('orders_order_lines', 0);
	}

	#[Test]
	public function it_should_reject_a_decimal_quantity_as_a_validation_error(): void
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => Quantity::MAX + 0.5],
			],
		]);

		$this->assertValidationProblem($response);
		$this->assertDatabaseCount('orders', 0);
	}

	#[Test]
	public function it_should_reject_a_client_supplied_status(): void
	{
		$response = $this->postJson('/orders', [
			'status' => 'confirmed',
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => 1],
			],
		]);

		$this->assertValidationProblem($response);
	}

	#[Test]
	public function it_should_reject_a_client_supplied_identifier(): void
	{
		$response = $this->postJson('/orders', [
			'id' => UuidMother::create(),
			'lines' => [
				['productId' => UuidMother::create(), 'quantity' => 1],
			],
		]);

		$this->assertValidationProblem($response);
	}

	private function assertValidationProblem(TestResponse $response): void
	{
		$response->assertStatus(422);
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath('errorCode', 'order_validation_failed');
		$response->assertJsonPath('status', 422);
		$response->assertJsonPath('type', 'https://stockflow.example/problems/order-validation-failed');
		self::assertIsArray($response->json('errors'));
	}

	private function assertQuantityExceedsMaximumProblem(TestResponse $response, int $quantity): void
	{
		$response->assertStatus(422);
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath('errorCode', 'order_quantity_exceeds_maximum');
		$response->assertJsonPath('status', 422);
		$response->assertJsonPath('type', 'https://stockflow.example/problems/order-quantity-exceeds-maximum');
		self::assertStringContainsString((string) $quantity, (string) $response->json('detail'));
	}
}
