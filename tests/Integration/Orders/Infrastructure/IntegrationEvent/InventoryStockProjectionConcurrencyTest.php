<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\IntegrationEvent;

use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Manager\Orders\Application\InventoryAvailability\Update\InventoryStockState;
use Manager\Orders\Application\InventoryAvailability\Update\UpdateInventoryAvailability;
use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use Manager\Orders\Domain\InventoryAvailability\ProjectionApplyOutcome;
use Manager\Orders\Infrastructure\Persistence\Repositories\MySqlInventoryAvailabilityRepository;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Throwable;

final class InventoryStockProjectionConcurrencyTest extends OrdersIntegrationTestCase
{
	private UpdateInventoryAvailability $update;

	/** @var array<int, resource> */
	private array $workers = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->workers = [];
		$this->update = new UpdateInventoryAvailability($this->service(InventoryAvailabilityRepository::class));
	}

	protected function tearDown(): void
	{
		$this->terminateWorkers();

		parent::tearDown();
	}

	#[Test]
	public function it_should_create_one_projection_when_two_first_events_for_the_same_product_arrive_concurrently(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$parentStockItemId = UuidMother::create();
		$childStockItemId = UuidMother::create();

		$child = $this->forkProjectionWorker($productId, $childStockItemId, 10, 2, '2026-11-24T12:00:10Z');
		$childConnectionId = $this->awaitReady($child);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $parentStockItemId, 20, 5, '2026-11-24T12:00:20Z'),
			function () use ($child, $childConnectionId): void {
				$this->startWorker($child);
				$this->awaitProjectionLockWait($childConnectionId);
			}
		);

		$result = $this->awaitWorker($child);
		$rows = $this->projectionRows($productId);

		self::assertTrue($result['ok']);
		self::assertSame(0, $result['transaction_level']);
		self::assertSame(ProjectionApplyOutcome::STALE->value, $result['result']['outcome']);
		self::assertCount(1, $rows);
		self::assertSame($parentStockItemId, $rows[0]->stock_item_id);
		self::assertSame(20, (int) $rows[0]->on_hand);
		self::assertSame(5, (int) $rows[0]->reserved);
		self::assertSame('2026-11-24 12:00:20', $rows[0]->source_occurred_at);
	}

	#[Test]
	public function it_should_keep_the_newer_state_when_two_first_events_for_the_same_product_arrive_concurrently(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$parentStockItemId = UuidMother::create();
		$childStockItemId = UuidMother::create();

		$child = $this->forkProjectionWorker($productId, $childStockItemId, 25, 7, '2026-11-24T12:00:30Z');
		$childConnectionId = $this->awaitReady($child);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $parentStockItemId, 20, 5, '2026-11-24T12:00:20Z'),
			function () use ($child, $childConnectionId): void {
				$this->startWorker($child);
				$this->awaitProjectionLockWait($childConnectionId);
			}
		);

		$result = $this->awaitWorker($child);
		$rows = $this->projectionRows($productId);

		self::assertTrue($result['ok']);
		self::assertSame(0, $result['transaction_level']);
		self::assertSame(ProjectionApplyOutcome::APPLIED->value, $result['result']['outcome']);
		self::assertCount(1, $rows);
		self::assertSame($childStockItemId, $rows[0]->stock_item_id);
		self::assertSame(25, (int) $rows[0]->on_hand);
		self::assertSame(7, (int) $rows[0]->reserved);
		self::assertSame('2026-11-24 12:00:30', $rows[0]->source_occurred_at);
	}

	#[Test]
	public function it_should_keep_the_newer_state_when_two_updates_for_the_same_projection_arrive_concurrently(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();
		$this->connection->transaction(fn () => $this->apply($productId, $stockItemId, 10, 1, '2026-11-24T12:00:00Z'));

		$child = $this->forkProjectionWorker($productId, $stockItemId, 30, 8, '2026-11-24T12:00:40Z');
		$childConnectionId = $this->awaitReady($child);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $stockItemId, 20, 5, '2026-11-24T12:00:30Z'),
			function () use ($child, $childConnectionId): void {
				$this->startWorker($child);
				$this->awaitProjectionLockWait($childConnectionId);
			}
		);

		$result = $this->awaitWorker($child);
		$rows = $this->projectionRows($productId);

		self::assertTrue($result['ok']);
		self::assertSame(0, $result['transaction_level']);
		self::assertSame(ProjectionApplyOutcome::APPLIED->value, $result['result']['outcome']);
		self::assertCount(1, $rows);
		self::assertSame(30, (int) $rows[0]->on_hand);
		self::assertSame(8, (int) $rows[0]->reserved);
		self::assertSame('2026-11-24 12:00:40', $rows[0]->source_occurred_at);
	}

	#[Test]
	public function it_should_keep_the_newer_state_when_an_older_event_arrives_concurrently_with_a_newer_update(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();
		$this->connection->transaction(fn () => $this->apply($productId, $stockItemId, 10, 1, '2026-11-24T12:00:00Z'));

		$child = $this->forkProjectionWorker($productId, $stockItemId, 10, 2, '2026-11-24T12:00:20Z');
		$childConnectionId = $this->awaitReady($child);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $stockItemId, 20, 5, '2026-11-24T12:00:30Z'),
			function () use ($child, $childConnectionId): void {
				$this->startWorker($child);
				$this->awaitProjectionLockWait($childConnectionId);
			}
		);

		$result = $this->awaitWorker($child);
		$rows = $this->projectionRows($productId);

		self::assertTrue($result['ok']);
		self::assertSame(0, $result['transaction_level']);
		self::assertSame(ProjectionApplyOutcome::STALE->value, $result['result']['outcome']);
		self::assertCount(1, $rows);
		self::assertSame(20, (int) $rows[0]->on_hand);
		self::assertSame(5, (int) $rows[0]->reserved);
		self::assertSame('2026-11-24 12:00:30', $rows[0]->source_occurred_at);
	}

	#[Test]
	public function it_should_not_deadlock_when_two_first_events_for_the_same_product_arrive_concurrently(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$olderChild = $this->forkProjectionWorker($productId, $stockItemId, 20, 5, '2026-11-24T12:00:20Z');
		$newerChild = $this->forkProjectionWorker($productId, $stockItemId, 30, 8, '2026-11-24T12:00:30Z');
		$olderConnectionId = $this->awaitReady($olderChild);
		$newerConnectionId = $this->awaitReady($newerChild);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $stockItemId, 10, 1, '2026-11-24T12:00:10Z'),
			function () use ($olderChild, $newerChild, $olderConnectionId, $newerConnectionId): void {
				$this->startWorker($olderChild);
				$this->startWorker($newerChild);
				$this->awaitProjectionLockWait($olderConnectionId);
				$this->awaitProjectionLockWait($newerConnectionId);
			}
		);

		$results = [$this->awaitWorker($olderChild), $this->awaitWorker($newerChild)];
		$rows = $this->projectionRows($productId);
		$outcomes = array_map(static fn (array $result): string => $result['result']['outcome'], $results);

		foreach ($results as $result) {
			self::assertTrue($result['ok'], (string) ($result['message'] ?? ''));
			self::assertSame(0, $result['transaction_level']);
		}

		self::assertContains(ProjectionApplyOutcome::APPLIED->value, $outcomes);
		self::assertCount(1, $rows);
		self::assertSame(30, (int) $rows[0]->on_hand);
		self::assertSame(8, (int) $rows[0]->reserved);
		self::assertSame('2026-11-24 12:00:30', $rows[0]->source_occurred_at);
	}

	#[Test]
	public function it_should_serialize_the_first_insert_and_the_second_transaction_on_the_primary_key(): void
	{
		$this->requirePcntl();

		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$child = $this->forkProjectionWorker($productId, $stockItemId, 25, 7, '2026-11-24T12:00:30Z');
		$childConnectionId = $this->awaitReady($child);

		$this->holdParentTransaction(
			fn () => $this->apply($productId, $stockItemId, 20, 5, '2026-11-24T12:00:20Z'),
			function () use ($child, $childConnectionId): void {
				$this->startWorker($child);
				$this->awaitProjectionLockWait($childConnectionId);
			}
		);

		$result = $this->awaitWorker($child);
		$rows = $this->projectionRows($productId);

		self::assertTrue($result['ok']);
		self::assertSame(ProjectionApplyOutcome::APPLIED->value, $result['result']['outcome']);
		self::assertCount(1, $rows);
		self::assertSame('2026-11-24 12:00:30', $rows[0]->source_occurred_at);

		$row = $this->connection->selectOne(
			'SELECT COUNT(*) AS total FROM orders_inventory_availability WHERE product_id = ?',
			[$productId]
		);

		self::assertNotNull($row);
		self::assertSame(1, (int) $row->total);
	}

	private function apply(
		string $productId,
		string $stockItemId,
		int $onHand,
		int $reserved,
		string $sourceOccurredAt,
	): ProjectionApplyOutcome {
		return ($this->update)(new InventoryStockState(
			$productId,
			$stockItemId,
			$onHand,
			$reserved,
			new DateTimeImmutable($sourceOccurredAt),
		));
	}

	/**
	 * @param callable(): ProjectionApplyOutcome $parentWork
	 * @param callable(): void $whileHeld
	 */
	private function holdParentTransaction(callable $parentWork, callable $whileHeld): void
	{
		$this->connection->beginTransaction();

		try {
			$outcome = $parentWork();
			self::assertSame(ProjectionApplyOutcome::APPLIED, $outcome);
			$whileHeld();
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}
	}

	private function trackNewProduct(): string
	{
		$productId = UuidMother::create();
		$this->trackProduct($productId);

		return $productId;
	}

	/**
	 * @return list<object>
	 */
	private function projectionRows(string $productId): array
	{
		return $this->connection->table('orders_inventory_availability')
			->where('product_id', $productId)
			->get()
			->all();
	}

	/**
	 * @param callable(Connection): mixed $operation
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
				$connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id', [], false)->id;
				$this->writeSignal($childSocket, sprintf("ready:%d\n", $connectionId));
				$start = fread($childSocket, 2);

				if ($start !== 'go') {
					throw new RuntimeException('The concurrency worker did not receive the start signal.');
				}

				$result = $operation($connection);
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

			fwrite($childSocket, json_encode($payload, JSON_THROW_ON_ERROR));
			fflush($childSocket);
			fclose($childSocket);

			exit(0);
		}

		fclose($childSocket);
		$this->workers[$pid] = $parentSocket;

		return $pid;
	}

	private function forkProjectionWorker(
		string $productId,
		string $stockItemId,
		int $onHand,
		int $reserved,
		string $sourceOccurredAt,
	): int {
		return $this->forkWorker(function (Connection $connection) use (
			$productId,
			$stockItemId,
			$onHand,
			$reserved,
			$sourceOccurredAt,
		): array {
			$repository = new MySqlInventoryAvailabilityRepository($connection);
			$update = new UpdateInventoryAvailability($repository);
			$connection->beginTransaction();

			try {
				$outcome = $update(new InventoryStockState(
					$productId,
					$stockItemId,
					$onHand,
					$reserved,
					new DateTimeImmutable($sourceOccurredAt),
				));
				$connection->commit();
			} catch (Throwable $error) {
				if ($connection->transactionLevel() > 0) {
					$connection->rollBack();
				}

				throw $error;
			}

			return ['outcome' => $outcome->value];
		});
	}

	private function awaitReady(int $pid): int
	{
		$socket = $this->workerSocket($pid);
		stream_set_timeout($socket, 10);
		$signal = fgets($socket);
		$signal = is_string($signal) ? trim($signal) : '';

		if (!str_starts_with($signal, 'ready:')) {
			$this->fail(sprintf('The concurrency worker <%d> did not become ready.', $pid));
		}

		$connectionId = substr($signal, strlen('ready:'));

		if ($connectionId === '' || !ctype_digit($connectionId)) {
			$this->fail(sprintf('The concurrency worker <%d> reported an invalid connection identifier.', $pid));
		}

		return (int) $connectionId;
	}

	/**
	 * Waits until the worker's MySQL connection is blocked on an InnoDB row
	 * lock for the projection table.
	 *
	 * The worker announces the connection id obtained from CONNECTION_ID(), so
	 * performance_schema.data_lock_waits is filtered by that exact
	 * PROCESSLIST_ID. This avoids global counters that could report a wait
	 * caused by another connection. The Docker testing user receives SELECT on
	 * data_lock_waits, threads and data_locks in create-testing-database.sh.
	 */
	private function awaitProjectionLockWait(int $connectionId): void
	{
		$deadline = microtime(true) + 10.0;

		do {
			$row = $this->connection->selectOne(
				'SELECT 1 AS waiting '
				. 'FROM performance_schema.data_lock_waits w '
				. 'JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID '
				. 'JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID '
				. 'WHERE t.PROCESSLIST_ID = ? '
				. 'AND l.OBJECT_SCHEMA = DATABASE() '
				. 'AND l.OBJECT_NAME = ? '
				. "AND l.LOCK_TYPE = 'RECORD' "
				. "AND l.LOCK_STATUS = 'WAITING' "
				. "AND l.INDEX_NAME = 'PRIMARY' "
				. 'LIMIT 1',
				[$connectionId, 'orders_inventory_availability']
			);

			if ($row !== null) {
				return;
			}

			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->fail(sprintf(
			'The concurrency worker connection <%d> did not enter a projection row-lock wait.',
			$connectionId
		));
	}

	private function startWorker(int $pid): void
	{
		$this->writeSignal($this->workerSocket($pid), 'go');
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
			$this->markTestSkipped('pcntl is required for the inventory availability projection concurrency tests.');
		}
	}
}
