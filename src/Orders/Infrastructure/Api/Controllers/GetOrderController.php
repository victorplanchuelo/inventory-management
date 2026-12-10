<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Api\Controllers;

use Illuminate\Http\JsonResponse;
use Manager\Orders\Application\Order\Get\GetOrderQuery;
use Manager\Orders\Application\Order\OrderResponse;
use Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse;
use Manager\Shared\ApiBaseController;
use Manager\Shared\Domain\Bus\Query\QueryBus;
use Ramsey\Uuid\Uuid;

final class GetOrderController extends ApiBaseController
{
	public function __construct(private readonly QueryBus $bus) {}

	public function __invoke(string $orderId): JsonResponse
	{
		if (!Uuid::isValid($orderId)) {
			return OrderProblemResponse::orderNotFound();
		}

		$response = $this->bus->ask(new GetOrderQuery($orderId));

		if (!$response instanceof OrderResponse) {
			return OrderProblemResponse::orderNotFound($orderId);
		}

		return new JsonResponse($response->toArray());
	}
}
