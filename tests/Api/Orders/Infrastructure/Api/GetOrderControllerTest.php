<?php

declare(strict_types=1);

namespace Tests\Api\Orders\Infrastructure\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\TestCase;

final class GetOrderControllerTest extends TestCase
{
	use RefreshDatabase;

	#[Test]
	public function it_should_return_a_persisted_order(): void
	{
		$productId = UuidMother::create();
		$created = $this->postJson('/orders', [
			'lines' => [
				['productId' => $productId, 'quantity' => 2],
			],
		]);
		$created->assertCreated();
		$orderId = (string) $created->json('id');

		$response = $this->getJson('/orders/' . $orderId);

		$response->assertOk();
		$response->assertExactJson([
			'id' => $orderId,
			'status' => 'pending',
			'lines' => [
				['productId' => $productId, 'quantity' => 2],
			],
		]);
	}

	#[Test]
	public function it_should_preserve_the_consolidated_line_order(): void
	{
		$firstProductId = UuidMother::create();
		$secondProductId = UuidMother::create();
		$created = $this->postJson('/orders', [
			'lines' => [
				['productId' => $firstProductId, 'quantity' => 2],
				['productId' => $secondProductId, 'quantity' => 1],
				['productId' => $firstProductId, 'quantity' => 3],
			],
		]);
		$created->assertCreated();

		$response = $this->getJson('/orders/' . $created->json('id'));

		$response->assertOk();
		self::assertSame([
			['productId' => $firstProductId, 'quantity' => 5],
			['productId' => $secondProductId, 'quantity' => 1],
		], $response->json('lines'));
	}

	#[Test]
	public function it_should_return_a_problem_for_an_unknown_order(): void
	{
		$orderId = UuidMother::create();

		$response = $this->getJson('/orders/' . $orderId);

		$this->assertNotFoundProblem($response);
		$response->assertJsonPath('orderId', $orderId);
	}

	#[Test]
	public function it_should_return_a_problem_for_a_malformed_identifier(): void
	{
		$response = $this->getJson('/orders/not-a-uuid');

		$this->assertNotFoundProblem($response);
		$response->assertJsonMissingPath('orderId');
	}

	private function assertNotFoundProblem(TestResponse $response): void
	{
		$response->assertNotFound();
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath('type', 'https://stockflow.example/problems/order-not-found');
		$response->assertJsonPath('status', 404);
		$response->assertJsonPath('errorCode', 'order_not_found');
	}
}
