<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Api\Controllers;

use Illuminate\Http\JsonResponse;
use Manager\Orders\Application\Order\Cancel\Exception\OrderCancellationRequiresReservationReleaseException;
use Manager\Orders\Application\Order\Cancel\OrderCanceller;
use Manager\Orders\Domain\Exception\InvalidOrderTransitionException;
use Manager\Orders\Domain\Exception\OrderNotFoundException;
use Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse;
use Manager\Shared\ApiBaseController;
use Ramsey\Uuid\Uuid;

final class CancelOrderController extends ApiBaseController
{
	public function __construct(private readonly OrderCanceller $canceller) {}

	public function __invoke(string $orderId): JsonResponse
	{
		if (!Uuid::isValid($orderId)) {
			return OrderProblemResponse::orderNotFound();
		}

		try {
			$order = $this->canceller->cancel($orderId);
		} catch (OrderNotFoundException) {
			return OrderProblemResponse::orderNotFound($orderId);
		} catch (InvalidOrderTransitionException) {
			return OrderProblemResponse::invalidOrderTransition($orderId);
		} catch (OrderCancellationRequiresReservationReleaseException) {
			return OrderProblemResponse::cancellationRequiresReservationRelease($orderId);
		}

		return new JsonResponse($order->toArray());
	}
}
