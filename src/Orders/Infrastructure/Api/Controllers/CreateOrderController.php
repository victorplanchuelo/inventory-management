<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Api\Controllers;

use Illuminate\Http\JsonResponse;
use Manager\Orders\Application\Order\Create\OrderCreator;
use Manager\Orders\Domain\Exception\OrderQuantityExceedsMaximumException;
use Manager\Orders\Infrastructure\Api\Requests\CreateOrderRequest;
use Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse;
use Manager\Shared\ApiBaseController;

final class CreateOrderController extends ApiBaseController
{
	public function __construct(private readonly OrderCreator $creator) {}

	public function __invoke(CreateOrderRequest $request): JsonResponse
	{
		try {
			$order = $this->creator->create($request->lines());
		} catch (OrderQuantityExceedsMaximumException $exception) {
			return OrderProblemResponse::quantityExceedsMaximum($exception->quantity());
		}

		return new JsonResponse(
			$order->toArray(),
			201,
			['Location' => sprintf('/orders/%s', $order->id())]
		);
	}
}
