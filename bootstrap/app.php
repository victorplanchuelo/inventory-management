<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Manager\Inventory\Infrastructure\Console\ExportInventoryStockSnapshotCommand;
use Manager\Orders\Infrastructure\Console\ImportInventoryAvailabilitySnapshotCommand;
use Manager\Shared\Infrastructure\Bus\Event\RabbitMq\ConfigureRabbitMqCommand;
use Manager\Shared\Infrastructure\Bus\Event\RabbitMq\ConsumeRabbitMqDomainEventsCommand;
use Manager\Shared\Infrastructure\Bus\Event\RabbitMq\GenerateSupervisorRabbitMqConsumerFilesCommand;
use Manager\Shared\Infrastructure\Console\IntegrationEvent\ConfigureIntegrationRabbitMqCommand;
use Manager\Shared\Infrastructure\Console\IntegrationEvent\ConsumeIntegrationRabbitMqEventsCommand;
use Manager\Shared\Infrastructure\Console\IntegrationEvent\InboxStatusCommand;
use Manager\Shared\Infrastructure\Console\IntegrationEvent\PurgeInboxCommand;
use Manager\Shared\Infrastructure\Console\Outbox\OutboxStatusCommand;
use Manager\Shared\Infrastructure\Console\Outbox\PublishOutboxCommand;
use Manager\Shared\Infrastructure\Console\Outbox\PurgeOutboxCommand;
use Manager\Shared\Infrastructure\Console\Outbox\RequeueOutboxCommand;

return Application::configure(basePath: dirname(__DIR__))
	->withRouting(
		web: __DIR__ . '/../routes/web.php',
		commands: __DIR__ . '/../routes/console.php',
		health: '/up',
		then: function () {
			Route::prefix('orders')
				->name('orders.')
				->group(base_path('routes/orders.php'));

			Route::prefix('user')
				->name('user.')
				->group(base_path('routes/user.php'));
		}
	)
	->withCommands([
		ConfigureRabbitMqCommand::class,
		ConfigureIntegrationRabbitMqCommand::class,
		ConsumeRabbitMqDomainEventsCommand::class,
		ConsumeIntegrationRabbitMqEventsCommand::class,
		GenerateSupervisorRabbitMqConsumerFilesCommand::class,
		ExportInventoryStockSnapshotCommand::class,
		ImportInventoryAvailabilitySnapshotCommand::class,
		InboxStatusCommand::class,
		PublishOutboxCommand::class,
		PurgeInboxCommand::class,
		PurgeOutboxCommand::class,
		RequeueOutboxCommand::class,
		OutboxStatusCommand::class,
	])
	->withMiddleware(function (Middleware $middleware) {
		//
	})
	->withExceptions(function (Exceptions $exceptions) {
		//
	})->create();
