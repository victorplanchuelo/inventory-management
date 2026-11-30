<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Manager\Inventory\Application\IntegrationEvent\StockItemIntegrationEventMapper;
use Manager\Inventory\Application\IntegrationEvent\StockItemIntegrationEventRecorder;
use Manager\Inventory\Application\Snapshot\ExportInventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshot;
use Manager\Inventory\Domain\ValueObject\ProductId;
use Manager\Inventory\Domain\ValueObject\Quantity;
use Manager\Inventory\Infrastructure\Persistence\Mappers\StockItemPersistenceMapper;
use Manager\Inventory\Infrastructure\Persistence\MySqlStockMutationGate;
use Manager\Inventory\Infrastructure\Persistence\Repositories\MySqlInventoryStockSnapshotReader;
use Manager\Inventory\Infrastructure\Persistence\Repositories\MySqlStockItemRepository;
use Manager\Shared\Infrastructure\Outbox\MySqlOutboxRecorder;
use Manager\Shared\Infrastructure\Outbox\OutboxProducerValidator;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Integration\Inventory\InventoryIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Throwable;

final class InventoryStockSnapshotFenceConcurrencyTest extends InventoryIntegrationTestCase
{
	private const FENCE_TABLE = 'inventory_stock_mutation_fence';
	private const LOCK_TIMEOUT_SECONDS = 10.0;

	/** @var list<string> */
	private array $snapshotStockItemIds = [];

	/** @var array<int, resource> */
	private array $workers = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->snapshotStockItemIds = [];
		$this->workers = [];
	}

	protected function tearDown(): void
	{
		$this->terminateWorkers();

		foreach ($this->snapshotStockItemIds as $stockItemId) {
			$eventIds = $this->connection->table('outbox')
				->where('aggregate_id', $stockItemId)
				->pluck('event_id')
				->all();

			foreach ($eventIds as $eventId) {
				if (is_string($eventId)) {
					$this->trackOutboxEvent($eventId);
				}
			}
		}

		parent::tearDown();
	}

	#[Test]
	public function it_should_wait_for_an_open_stock_mutation_and_include_its_state_in_the_snapshot(): void
	{
		$this->requirePcntl();

		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);

		$writer = $this->forkWorker(function (Connection $connection, mixed $socket) use ($productId): array {
			$this->mutateStockInChild($connection, $productId, function () use ($socket): void {
				$this->writeSignal($socket, "locked\n");
				$this->awaitChildSignal($socket, 'commit');
			});

			return [];
		});
		$writerConnectionId = $this->awaitReady($writer);
		$this->startWorker($writer);
		$this->awaitSignal($writer, 'locked');

		$this->awaitHeldRecordLock(
			fn (): bool => $this->heldRecordLock($writerConnectionId, self::FENCE_TABLE, 'S'),
			'The open stock mutation did not hold the shared fence lock.'
		);

		$exporter = $this->forkWorker(function (Connection $connection): array {
			$snapshot = (new ExportInventoryStockSnapshot(new MySqlInventoryStockSnapshotReader($connection)))();

			return $this->snapshotPayload($snapshot);
		});
		$exporterConnectionId = $this->awaitReady($exporter);
		$this->startWorker($exporter);

		$wait = $this->awaitLockWait(
			fn (): ?array => $this->lockWait($exporterConnectionId, $writerConnectionId, self::FENCE_TABLE),
			'The exporter did not wait for the open stock mutation.'
		);

		self::assertStringStartsWith('X', $wait['requesting_mode']);
		self::assertStringStartsWith('S', $wait['blocking_mode']);

		$this->writeSignal($this->workerSocket($writer), "commit\n");

		$writerPayload = $this->awaitWorker($writer);
		self::assertTrue($writerPayload['ok'] ?? false, $this->workerFailure($writerPayload));
		self::assertSame(0, $writerPayload['transaction_level']);

		$exportPayload = $this->awaitWorker($exporter);
		self::assertTrue($exportPayload['ok'] ?? false, $this->workerFailure($exportPayload));
		self::assertSame(0, $exportPayload['transaction_level']);

		$snapshot = $this->snapshotResult($exportPayload);
		$generatedAt = new DateTimeImmutable($snapshot['generatedAt'], new DateTimeZone('UTC'));
		$exportedRow = $snapshot['rows'][$productId] ?? null;

		self::assertNotNull($exportedRow);
		self::assertSame(15, $exportedRow['onHand']);
		self::assertSame(0, $exportedRow['reserved']);

		$sourceOccurredAt = new DateTimeImmutable($exportedRow['sourceOccurredAt'], new DateTimeZone('UTC'));
		self::assertGreaterThan($sourceOccurredAt, $generatedAt);

		$event = $this->stockAddedEvent($stockItemId);
		self::assertNotNull($event);
		$this->trackOutboxEvent((string) $event->event_id);

		$eventOccurredAt = new DateTimeImmutable((string) $event->occurred_at, new DateTimeZone('UTC'));
		self::assertLessThanOrEqual($sourceOccurredAt, $eventOccurredAt);
		self::assertLessThan($generatedAt, $eventOccurredAt);
	}

	#[Test]
	public function it_should_block_a_stock_mutation_started_during_the_export_and_emit_a_later_event(): void
	{
		$this->requirePcntl();

		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);

		$writer = $this->forkWorker(function (Connection $connection) use ($productId): array {
			$this->mutateStockInChild($connection, $productId, static function (): void {});

			return [];
		});
		$writerConnectionId = $this->awaitReady($writer);

		$exporter = $this->forkWorker(function (Connection $connection): array {
			$snapshot = (new ExportInventoryStockSnapshot(new MySqlInventoryStockSnapshotReader($connection)))();

			return $this->snapshotPayload($snapshot);
		});
		$exporterConnectionId = $this->awaitReady($exporter);
		$this->startWorker($exporter);

		$this->awaitHeldRecordLock(
			fn (): bool => $this->heldRecordLock($exporterConnectionId, self::FENCE_TABLE, 'X'),
			'The exporter did not hold the exclusive fence lock.'
		);

		$this->startWorker($writer);

		$wait = $this->awaitLockWait(
			fn (): ?array => $this->lockWait($writerConnectionId, $exporterConnectionId, self::FENCE_TABLE),
			'The stock mutation did not wait for the exporter.'
		);

		self::assertStringStartsWith('S', $wait['requesting_mode']);
		self::assertStringStartsWith('X', $wait['blocking_mode']);

		$exportPayload = $this->awaitWorker($exporter);
		self::assertTrue($exportPayload['ok'] ?? false, $this->workerFailure($exportPayload));
		self::assertSame(0, $exportPayload['transaction_level']);

		$writerPayload = $this->awaitWorker($writer);
		self::assertTrue($writerPayload['ok'] ?? false, $this->workerFailure($writerPayload));
		self::assertSame(0, $writerPayload['transaction_level']);

		$snapshot = $this->snapshotResult($exportPayload);
		$generatedAt = new DateTimeImmutable($snapshot['generatedAt'], new DateTimeZone('UTC'));
		$exportedRow = $snapshot['rows'][$productId] ?? null;

		self::assertNotNull($exportedRow);
		self::assertSame(10, $exportedRow['onHand']);
		self::assertSame(0, $exportedRow['reserved']);

		$finalRow = $this->connection->table('inventory_stock_items')
			->where('id', $stockItemId)
			->first();

		self::assertNotNull($finalRow);
		self::assertSame(15, (int) $finalRow->on_hand);

		$event = $this->stockAddedEvent($stockItemId);
		self::assertNotNull($event);
		$this->trackOutboxEvent((string) $event->event_id);

		$eventOccurredAt = new DateTimeImmutable((string) $event->occurred_at, new DateTimeZone('UTC'));
		self::assertGreaterThan($generatedAt, $eventOccurredAt);
	}

	private function mutateStockInChild(Connection $connection, string $productId, callable $beforeCommit): void
	{
		$connection->beginTransaction();

		try {
			(new MySqlStockMutationGate($connection))->enter();

			$repository = new MySqlStockItemRepository($connection, new StockItemPersistenceMapper());
			$stockItem = $repository->readByProductIdForUpdate(new ProductId($productId));

			if ($stockItem === null) {
				throw new RuntimeException(sprintf('The stock item for product <%s> was not found.', $productId));
			}

			$stockItem->addStock(new Quantity(5));
			$repository->save($stockItem);

			(new StockItemIntegrationEventRecorder(
				new MySqlOutboxRecorder($connection, new OutboxProducerValidator(['inventory'])),
				new StockItemIntegrationEventMapper()
			))->record($stockItem);

			$beforeCommit();

			$connection->commit();
		} catch (Throwable $error) {
			if ($connection->transactionLevel() > 0) {
				$connection->rollBack();
			}

			throw $error;
		}
	}

	private function insertStockItem(string $stockItemId, string $productId, int $onHand): void
	{
		$this->trackStockItem($stockItemId);
		$this->snapshotStockItemIds[] = $stockItemId;

		$now = gmdate('Y-m-d H:i:s');

		$this->connection->table('inventory_stock_items')->insert([
			'id' => $stockItemId,
			'product_id' => $productId,
			'on_hand' => $onHand,
			'reserved' => 0,
			'created_at' => $now,
			'updated_at' => $now,
		]);
	}

	/**
	 * @return array{generatedAt: string, rows: array<string, array{onHand: int, reserved: int, sourceOccurredAt: string}>}
	 */
	private function snapshotPayload(InventoryStockSnapshot $snapshot): array
	{
		$rows = [];

		foreach ($snapshot->rows() as $row) {
			$rows[$row->productId()] = [
				'onHand' => $row->onHand(),
				'reserved' => $row->reserved(),
				'sourceOccurredAt' => $row->sourceOccurredAt()->format('Y-m-d H:i:s'),
			];
		}

		return [
			'generatedAt' => $snapshot->generatedAt()->format('Y-m-d H:i:s'),
			'rows' => $rows,
		];
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{generatedAt: string, rows: array<string, array{onHand: int, reserved: int, sourceOccurredAt: string}>}
	 */
	private function snapshotResult(array $payload): array
	{
		$result = $payload['result'] ?? null;

		if (
			!is_array($result)
			|| !isset($result['generatedAt'])
			|| !is_string($result['generatedAt'])
			|| !isset($result['rows'])
			|| !is_array($result['rows'])
		) {
			throw new RuntimeException('The export worker returned an invalid snapshot payload.');
		}

		/** @var array{generatedAt: string, rows: array<string, array{onHand: int, reserved: int, sourceOccurredAt: string}>} $result */
		return $result;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function workerFailure(array $payload): string
	{
		$message = $payload['message'] ?? null;

		return is_string($message) ? $message : 'The concurrency worker failed without a message.';
	}

	private function stockAddedEvent(string $stockItemId): ?object
	{
		return $this->connection->table('outbox')
			->where('aggregate_id', $stockItemId)
			->where('event_name', 'inventory.stock_added')
			->first();
	}

	private function heldRecordLock(int $connectionId, string $table, string $modePrefix): bool
	{
		$rows = $this->connection->select(
			'SELECT dl.LOCK_MODE
			 FROM performance_schema.data_locks dl
			 INNER JOIN performance_schema.threads t ON t.THREAD_ID = dl.THREAD_ID
			 WHERE t.PROCESSLIST_ID = ?
			   AND dl.OBJECT_SCHEMA = DATABASE()
			   AND dl.OBJECT_NAME = ?
			   AND dl.LOCK_TYPE = ?',
			[$connectionId, $table, 'RECORD']
		);

		foreach ($rows as $row) {
			if (isset($row->LOCK_MODE) && is_string($row->LOCK_MODE) && str_starts_with($row->LOCK_MODE, $modePrefix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array{requesting_mode: string, blocking_mode: string}|null
	 */
	private function lockWait(int $requestingConnectionId, int $blockingConnectionId, string $table): ?array
	{
		$row = $this->connection->selectOne(
			'SELECT rl.LOCK_MODE AS requesting_mode, bl.LOCK_MODE AS blocking_mode
			 FROM performance_schema.data_lock_waits w
			 INNER JOIN performance_schema.data_locks rl ON rl.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID
			 INNER JOIN performance_schema.data_locks bl ON bl.ENGINE_LOCK_ID = w.BLOCKING_ENGINE_LOCK_ID
			 INNER JOIN performance_schema.threads rt ON rt.THREAD_ID = rl.THREAD_ID
			 INNER JOIN performance_schema.threads bt ON bt.THREAD_ID = bl.THREAD_ID
			 WHERE rt.PROCESSLIST_ID = ?
			   AND bt.PROCESSLIST_ID = ?
			   AND rl.OBJECT_SCHEMA = DATABASE()
			   AND rl.OBJECT_NAME = ?',
			[$requestingConnectionId, $blockingConnectionId, $table]
		);

		if ($row === null) {
			return null;
		}

		$requestingMode = $row->requesting_mode ?? null;
		$blockingMode = $row->blocking_mode ?? null;

		if (!is_string($requestingMode) || !is_string($blockingMode)) {
			return null;
		}

		return [
			'requesting_mode' => $requestingMode,
			'blocking_mode' => $blockingMode,
		];
	}

	private function awaitHeldRecordLock(callable $probe, string $message): void
	{
		$deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;

		do {
			if ($probe() === true) {
				return;
			}

			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->fail($message);
	}

	/**
	 * @return array{requesting_mode: string, blocking_mode: string}
	 */
	private function awaitLockWait(callable $probe, string $message): array
	{
		$deadline = microtime(true) + self::LOCK_TIMEOUT_SECONDS;

		do {
			$wait = $probe();

			if (is_array($wait)) {
				return $wait;
			}

			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->fail($message);
	}

	/**
	 * @param callable(Connection, mixed): mixed $operation
	 */
	private function forkWorker(callable $operation): int
	{
		[$parentSocket, $childSocket] = $this->socketPair();
		$pid = pcntl_fork();

		if ($pid === -1) {
			$this->fail('The concurrency worker could not be forked.');
		}

		if ($pid === 0) {
			fclose($parentSocket);
			$connection = null;

			try {
				DB::purge();
				DB::reconnect();
				$connection = DB::connection();
				$connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
				$this->writeSignal($childSocket, sprintf("ready:%d\n", $connectionId));
				$this->awaitChildSignal($childSocket, 'go');

				$result = $operation($connection, $childSocket);
				$payload = [
					'ok' => true,
					'result' => $result,
					'transaction_level' => $connection->transactionLevel(),
				];
			} catch (Throwable $error) {
				$payload = [
					'ok' => false,
					'error' => $error::class,
					'message' => $error->getMessage(),
					'transaction_level' => $connection instanceof Connection ? $connection->transactionLevel() : -1,
				];
			}

			fwrite($childSocket, json_encode($payload, JSON_THROW_ON_ERROR) . "\n");
			fflush($childSocket);
			fclose($childSocket);

			exit(0);
		}

		fclose($childSocket);
		$this->workers[$pid] = $parentSocket;

		return $pid;
	}

	private function awaitReady(int $pid): int
	{
		$connectionId = $this->awaitSignal($pid, 'ready:');

		if ($connectionId === '' || !ctype_digit($connectionId)) {
			$this->fail(sprintf('The concurrency worker <%d> reported an invalid connection identifier.', $pid));
		}

		return (int) $connectionId;
	}

	private function awaitSignal(int $pid, string $prefix): string
	{
		$socket = $this->workerSocket($pid);
		stream_set_timeout($socket, 10);
		$line = fgets($socket);
		$line = is_string($line) ? trim($line) : '';

		if (!str_starts_with($line, $prefix)) {
			$this->fail(sprintf('The concurrency worker <%d> did not send the <%s> signal.', $pid, $prefix));
		}

		return substr($line, strlen($prefix));
	}

	private function awaitChildSignal(mixed $socket, string $expected): void
	{
		$line = fgets($socket);
		$line = is_string($line) ? trim($line) : '';

		if ($line !== $expected) {
			throw new RuntimeException(sprintf('The concurrency worker expected the <%s> signal.', $expected));
		}
	}

	private function startWorker(int $pid): void
	{
		$this->writeSignal($this->workerSocket($pid), "go\n");
	}

	/**
	 * @return array<string, mixed>
	 */
	private function awaitWorker(int $pid): array
	{
		$socket = $this->workerSocket($pid);
		stream_set_timeout($socket, 20);
		$payload = stream_get_contents($socket);
		fclose($socket);
		unset($this->workers[$pid]);

		$status = 0;
		pcntl_waitpid($pid, $status);

		if (!is_string($payload) || $payload === '') {
			$this->fail(sprintf('The concurrency worker <%d> returned no payload.', $pid));
		}

		$decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

		if (!is_array($decoded)) {
			$this->fail(sprintf('The concurrency worker <%d> returned an invalid payload.', $pid));
		}

		return $decoded;
	}

	/**
	 * @return array{resource, resource}
	 */
	private function socketPair(): array
	{
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

		if ($pair === false) {
			$this->fail('The concurrency socket pair could not be created.');
		}

		return $pair;
	}

	/**
	 * @param resource $socket
	 */
	private function writeSignal(mixed $socket, string $signal): void
	{
		if (fwrite($socket, $signal) === false) {
			throw new RuntimeException('The concurrency signal could not be written.');
		}

		fflush($socket);
	}

	/**
	 * @return resource
	 */
	private function workerSocket(int $pid): mixed
	{
		$socket = $this->workers[$pid] ?? null;

		if (!is_resource($socket)) {
			$this->fail(sprintf('The concurrency worker <%d> is not registered.', $pid));
		}

		return $socket;
	}

	private function terminateWorkers(): void
	{
		foreach ($this->workers as $pid => $socket) {
			if (is_resource($socket)) {
				fclose($socket);
			}

			$status = 0;
			$waited = pcntl_waitpid($pid, $status, WNOHANG);

			if ($waited === 0) {
				if (function_exists('posix_kill')) {
					posix_kill($pid, SIGKILL);
				}

				pcntl_waitpid($pid, $status);
			}
		}

		$this->workers = [];
	}

	private function requirePcntl(): void
	{
		if (!function_exists('pcntl_fork')) {
			$this->markTestSkipped('pcntl is required for the snapshot fence concurrency tests.');
		}
	}
}
