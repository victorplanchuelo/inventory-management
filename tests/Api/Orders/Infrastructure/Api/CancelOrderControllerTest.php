<?php

declare(strict_types=1);

namespace Tests\Api\Orders\Infrastructure\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\TestCase;

final class CancelOrderControllerTest extends TestCase
{
	use RefreshDatabase;

	#[Test]
	public function it_should_cancel_a_pending_order(): void
	{
		$productId = UuidMother::create();
		$orderId = $this->createOrder($productId, 2);

		$response = $this->postJson('/orders/' . $orderId . '/cancel');

		$response->assertOk();
		$response->assertExactJson([
			'id' => $orderId,
			'status' => 'cancelled',
			'lines' => [
				['productId' => $productId, 'quantity' => 2],
			],
		]);
		$this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'cancelled']);
	}

	#[Test]
	public function it_should_reject_a_repeated_cancellation_without_a_second_effect(): void
	{
		$orderId = $this->createOrder(UuidMother::create(), 2);
		$this->postJson('/orders/' . $orderId . '/cancel')->assertOk();
		$orderRowAfterFirstCancellation = DB::table('orders')->where('id', $orderId)->first();

		$response = $this->postJson('/orders/' . $orderId . '/cancel');

		$this->assertInvalidOrderTransitionProblem($response);
		$response->assertJsonPath('orderId', $orderId);
		$orderRow = DB::table('orders')->where('id', $orderId)->first();
		self::assertNotNull($orderRowAfterFirstCancellation);
		self::assertNotNull($orderRow);
		self::assertSame('cancelled', $orderRow->status);
		self::assertSame($orderRowAfterFirstCancellation->updated_at, $orderRow->updated_at);
	}

	#[Test]
	public function it_should_reject_cancelling_a_confirmed_order_without_reservation_release(): void
	{
		$orderId = $this->createOrder(UuidMother::create(), 1);
		DB::table('orders')->where('id', $orderId)->update(['status' => 'confirmed']);

		$response = $this->postJson('/orders/' . $orderId . '/cancel');

		$response->assertStatus(409);
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath(
			'type',
			'https://stockflow.example/problems/order-cancellation-requires-reservation-release'
		);
		$response->assertJsonPath('errorCode', 'order_cancellation_requires_reservation_release');
		$response->assertJsonPath('status', 409);
		$this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'confirmed']);
	}

	#[Test]
	public function it_should_return_a_problem_when_cancelling_an_unknown_order(): void
	{
		$orderId = UuidMother::create();

		$response = $this->postJson('/orders/' . $orderId . '/cancel');

		$this->assertNotFoundProblem($response);
		$response->assertJsonPath('orderId', $orderId);
	}

	#[Test]
	public function it_should_return_a_problem_for_a_malformed_identifier(): void
	{
		$response = $this->postJson('/orders/not-a-uuid/cancel');

		$this->assertNotFoundProblem($response);
		$response->assertJsonMissingPath('orderId');
	}

	private function createOrder(string $productId, int $quantity): string
	{
		$response = $this->postJson('/orders', [
			'lines' => [
				['productId' => $productId, 'quantity' => $quantity],
			],
		]);
		$response->assertCreated();

		return (string) $response->json('id');
	}

	private function assertNotFoundProblem(TestResponse $response): void
	{
		$response->assertNotFound();
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath('type', 'https://stockflow.example/problems/order-not-found');
		$response->assertJsonPath('errorCode', 'order_not_found');
		$response->assertJsonPath('status', 404);
	}

	private function assertInvalidOrderTransitionProblem(TestResponse $response): void
	{
		$response->assertStatus(409);
		$response->assertHeader('Content-Type', 'application/problem+json');
		$response->assertJsonPath('type', 'https://stockflow.example/problems/invalid-order-transition');
		$response->assertJsonPath('errorCode', 'invalid_order_transition');
		$response->assertJsonPath('status', 409);
	}
}
