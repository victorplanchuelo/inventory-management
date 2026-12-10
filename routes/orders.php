<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Manager\Orders\Infrastructure\Api\Controllers\CancelOrderController;
use Manager\Orders\Infrastructure\Api\Controllers\CreateOrderController;
use Manager\Orders\Infrastructure\Api\Controllers\GetInventoryAvailabilityController;
use Manager\Orders\Infrastructure\Api\Controllers\GetOrderController;

Route::get('/inventory-availability/{productId}', GetInventoryAvailabilityController::class)
	->whereUuid('productId');

Route::post('/', CreateOrderController::class);

Route::get('/{orderId}', GetOrderController::class);

Route::post('/{orderId}/cancel', CancelOrderController::class);
