<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Application;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Manager\Orders\Application\Order\Cancel\OrderCanceller;
use Manager\Orders\Domain\Exception\InvalidOrderTransitionException;
use Manager\Orders\Domain\Order;
use Manager\Orders\Domain\OrderLines;
use Manager\Orders\Domain\OrderRepository;
use Manager\Orders\Domain\ValueObject\OrderId;
use Manager\Orders\Infrastructure\Persistence\Mappers\OrderPersistenceMapper;
use Manager\Orders\Infrastructure\Persistence\Repositories\MySqlOrderRepository;
use Manager\Shared\Infrastructure\Database\MySqlTransactionalSession;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;
use Throwable;

final class OrderCancellationConcurrencyTest extends OrdersIntegrationTestCase
{
	private OrderRepository $repository;

	/** @var list<string> */
	private array $orderIds = [];

	/** @var array<int, resource> */
	private array $workers = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->orderIds = [];
		$this->workers = [];
		$this->repository = $this->service(OrderRepository::class);
	}

	protected function tearDown(): void
	{
		$this->terminateWorkers();

		try {
			if ($this->orderIds !== []) {
				$this->connection->table('orders')->whereIn('id', $this->orderIds)->delete();
			}
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * The parent holds the order row from a third connection while both workers
	 * wait on it. Removing lockForUpdate() from searchForUpdate() makes both
	 * cancellations succeed and this test fail.
	 */
	#[Test]
	public function it_should_apply_only_one_of_two_concurrent_cancellations(): void
	{
		$this->requirePcntl();

		$orderId = UuidMother::create();
		$productId = UuidMother::create();
		$this->repository->add(Order::create(
			new OrderId($orderId),
			OrderLines::fromPrimitives([
				['productId' => $productId, 'quantity' => 2],
			])
		));
		$this->orderIds[] = $orderId;

		$firstWorker = $this->forkWorker(
			fn (Connection $connection): mixed => $this->cancelInChild($connection, $orderId)
		);
		$secondWorker = $this->forkWorker(
			fn (Connection $connection): mixed => $this->cancelInChild($connection, $orderId)
		);

		$firstConnectionId = $this->awaitReady($firstWorker);
		$secondConnectionId = $this->awaitReady($secondWorker);

		// Hold the order row from an independent connection so both workers must
		// wait for the same database lock before they can read the order.
		$this->connection->beginTransaction();

		try {
			$this->connection->select('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
			$this->startWorker($firstWorker);
			$this->startWorker($secondWorker);
			$this->awaitWorkersWaitingForOrderLock([$firstConnectionId, $secondConnectionId]);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$results = [$this->awaitWorker($firstWorker), $this->awaitWorker($secondWorker)];
		$successes = array_values(array_filter($results, static fn (array $result): bool => $result['ok'] === true));
		$failures = array_values(array_filter($results, static fn (array $result): bool => $result['ok'] === false));

		self::assertCount(1, $successes);
		self::assertCount(1, $failures);
		self::assertSame('cancelled', $successes[0]['result']);
		self::assertSame(InvalidOrderTransitionException::class, $failures[0]['error']);
		self::assertSame(0, $successes[0]['transaction_level']);
		self::assertSame(0, $failures[0]['transaction_level']);

		$orderRow = $this->connection->table('orders')->where('id', $orderId)->first();
		$lineRows = $this->connection->table('orders_order_lines')->where('order_id', $orderId)->get();

		self::assertNotNull($orderRow);
		self::assertSame('cancelled', $orderRow->status);
		self::assertCount(1, $lineRows);
		self::assertSame($productId, $lineRows[0]->product_id);
		self::assertSame(2, (int) $lineRows[0]->quantity);
	}

	private function cancelInChild(Connection $connection, string $orderId): string
	{
		$repository = new MySqlOrderRepository($connection, new OrderPersistenceMapper());
		$canceller = new OrderCanceller($repository, new MySqlTransactionalSession($connection));

		return $canceller->cancel($orderId)->status();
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
				$connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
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
	 * Waits until both workers are blocked on the orders row lock held by the
	 * parent connection. The bounded poll only observes the database lock state;
	 * it is not the synchronization mechanism itself.
	 *
	 * @param list<int> $connectionIds
	 */
	private function awaitWorkersWaitingForOrderLock(array $connectionIds): void
	{
		$deadline = microtime(true) + 10.0;

		do {
			$rows = $this->connection->select(
				'SELECT DISTINCT t.PROCESSLIST_ID AS connection_id, p.INFO AS statement '
				. 'FROM performance_schema.data_lock_waits AS w '
				. 'INNER JOIN performance_schema.data_locks AS l '
				. 'ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID '
				. 'INNER JOIN performance_schema.threads AS t ON t.THREAD_ID = l.THREAD_ID '
				. 'INNER JOIN information_schema.processlist AS p ON p.ID = t.PROCESSLIST_ID '
				. 'WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = ?',
				['orders']
			);
			$waiting = [];

			foreach ($rows as $row) {
				$statement = is_string($row->statement) ? strtolower($row->statement) : '';

				if (str_contains($statement, 'orders') && str_contains($statement, 'for update')) {
					$waiting[] = (int) $row->connection_id;
				}
			}

			if (array_diff($connectionIds, $waiting) === []) {
				return;
			}

			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->fail('Both workers should be waiting for the orders row lock.');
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
			$this->markTestSkipped('pcntl is required for the order cancellation concurrency test.');
		}
	}
}
