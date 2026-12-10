<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Manager\Orders\Application\InventoryAvailability\Get\GetInventoryAvailabilityQueryHandler;
use Manager\Orders\Application\InventoryAvailability\Import\ImportInventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Import\InventoryAvailabilitySnapshotParser;
use Manager\Orders\Application\Order\Cancel\OrderCanceller;
use Manager\Orders\Application\Order\Create\OrderCreator;
use Manager\Orders\Application\Order\Get\GetOrderQueryHandler;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Infrastructure\IntegrationEvent\InventoryStockProjectionSubscriber;
use Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper;
use Manager\Orders\Infrastructure\Persistence\Repositories\MySqlInventoryAvailabilityRepository;
use Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository;
use Manager\Shared\Application\Transaction\TransactionalSession;
use Manager\Shared\Domain\UuidGenerator;
use Manager\Shared\Infrastructure\Inbox\InboxConnectionFactory;

final class OrdersServiceProvider extends ServiceProvider
{
	public function register(): void
	{
		$this->app->singleton(
			MySqlInventoryAvailabilityRepository::class,
			static fn (Application $app): MySqlInventoryAvailabilityRepository => new MySqlInventoryAvailabilityRepository(
				$app->make(InboxConnectionFactory::class)->connection()
			)
		);

		$this->app->alias(MySqlInventoryAvailabilityRepository::class, InventoryAvailabilityRepository::class);

		$this->app->singleton(InventoryAvailabilitySnapshotParser::class);
		$this->app->bind(
			ImportInventoryAvailabilitySnapshot::class,
			static fn (Application $app): ImportInventoryAvailabilitySnapshot => new ImportInventoryAvailabilitySnapshot(
				$app->make(InventoryAvailabilityRepository::class),
				$app->make(TransactionalSession::class)
			)
		);

		$this->app->tag(InventoryStockProjectionSubscriber::class, 'integration_event_subscriber');
		$this->app->tag(GetInventoryAvailabilityQueryHandler::class, 'query_handler');
		$this->app->tag(GetOrderQueryHandler::class, 'query_handler');

		$this->app->singleton(OrderPersistenceMapper::class);

		$this->app->singleton(
			MySqlOrderRepository::class,
			static function (Application $app): MySqlOrderRepository {
				/** @var DatabaseManager $databaseManager */
				$databaseManager = $app->make(DatabaseManager::class);

				return new MySqlOrderRepository($databaseManager->connection(), $app->make(OrderPersistenceMapper::class));
			}
		);

		$this->app->alias(MySqlOrderRepository::class, OrderRepository::class);

		$this->app->bind(
			OrderCreator::class,
			static fn (Application $app): OrderCreator => new OrderCreator(
				$app->make(OrderRepository::class),
				$app->make(TransactionalSession::class),
				$app->make(UuidGenerator::class)
			)
		);

		$this->app->bind(
			OrderCanceller::class,
			static fn (Application $app): OrderCanceller => new OrderCanceller(
				$app->make(OrderRepository::class),
				$app->make(TransactionalSession::class)
			)
		);
	}
}
