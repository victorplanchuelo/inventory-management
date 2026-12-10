<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Api\Responses;

use Illuminate\Http\JsonResponse;
use Manager\Orders\Domain\ValueObject\Quantity;

final class OrderProblemResponse
{
	private const TYPE_BASE = 'https://stockflow.example/problems/';

	/**
	 * @param array<string, list<string>> $errors
	 */
	public static function validationFailed(array $errors): JsonResponse
	{
		return self::problem(
			422,
			'order-validation-failed',
			'Order validation failed',
			'The request body is invalid.',
			'order_validation_failed',
			['errors' => $errors]
		);
	}

	public static function quantityExceedsMaximum(int $quantity): JsonResponse
	{
		return self::problem(
			422,
			'order-quantity-exceeds-maximum',
			'Order quantity exceeds maximum',
			sprintf('The order quantity <%d> exceeds the maximum allowed quantity <%d>.', $quantity, Quantity::MAX),
			'order_quantity_exceeds_maximum'
		);
	}

	public static function orderNotFound(?string $orderId = null): JsonResponse
	{
		return self::problem(
			404,
			'order-not-found',
			'Order not found',
			'The requested order does not exist.',
			'order_not_found',
			$orderId === null ? [] : ['orderId' => $orderId]
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 */
	private static function problem(
		int $status,
		string $type,
		string $title,
		string $detail,
		string $errorCode,
		array $extra = []
	): JsonResponse {
		return new JsonResponse(
			array_merge([
				'type' => self::TYPE_BASE . $type,
				'title' => $title,
				'status' => $status,
				'detail' => $detail,
				'errorCode' => $errorCode,
			], $extra),
			$status,
			['Content-Type' => 'application/problem+json']
		);
	}
}
