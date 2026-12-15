<?php

declare(strict_types=1);

namespace Tests\Shared\Infrastructure\PhpUnit;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\Shared\Domain\UuidMother;
use Throwable;

abstract class MySqlCoordinationTestCase extends InfrastructureTestCase
{
	protected ?Connection $connection = null;

	/** @var array<int, resource> */
	private array $workers = [];

	/** @var list<string> */
	private array $probeRequestIds = [];

	/** @var list<string> */
	private array $probeAttemptIds = [];

	/** @var list<string> */
	private array $stockItemIds = [];

	/** @var list<string> */
	private array $reservationIds = [];

	/** @var list<string> */
	private array $outboxAggregateIds = [];

	/** @var resource|null */
	private $serialLockHandle;

	private ?string $evidenceDirectory = null;

	/** @var array<string, mixed> */
	protected array $evidence = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->requirePcntl();

		$this->connection = DB::connection();
		self::assertSame(
			'testing',
			$this->connection->getDatabaseName(),
			'T1-T4 must run against the dedicated testing database.'
		);

		$this->probeRequestIds = [];
		$this->probeAttemptIds = [];
		$this->stockItemIds = [];
		$this->reservationIds = [];
		$this->outboxAggregateIds = [];

		$this->evidenceDirectory = getenv('T1T4_EVIDENCE_DIR') ?: '/tmp/opencode/t1t4-evidence';

		if (!is_dir($this->evidenceDirectory) && !mkdir($this->evidenceDirectory, 0777, true) && !is_dir(
			$this->evidenceDirectory
		)) {
			$this->fail('The T1-T4 evidence directory could not be created.');
		}

		$this->acquireSerialLock();

		$this->evidence = [
			'test' => $this->name(),
			'php' => PHP_VERSION,
			'mysql' => $this->serverInfo($this->connection),
			'started_at' => gmdate('c'),
			'isolation_witnesses' => [],
		];

		$this->createProbeTables();
	}

	protected function tearDown(): void
	{
		try {
			$this->terminateWorkers();

			if ($this->connection === null) {
				$this->connection = DB::connection();
			}

			$this->settleTransaction($this->connection);

			$this->captureFinalState();
			$this->cleanFixtures();
			$this->dropProbeTables();
		} finally {
			$this->evidence['finished_at'] = gmdate('c');
			$this->writeEvidence();
			$this->releaseSerialLock();
			parent::tearDown();
		}
	}

	protected function requirePcntl(): void
	{
		if (!function_exists('pcntl_fork')) {
			$this->markTestSkipped('pcntl is required for the T1-T4 coordination tests.');
		}
	}

	/**
	 * The T1-T4 evidence must not be produced by parallel test processes sharing
	 * the probe tables.
	 */
	private function acquireSerialLock(): void
	{
		$path = (string) $this->evidenceDirectory . '/t1t4.lock';
		$handle = fopen($path, 'c');

		if ($handle === false) {
			$this->fail('The T1-T4 serial lock could not be opened.');
		}

		if (!flock($handle, LOCK_EX | LOCK_NB)) {
			fclose($handle);
			$this->fail('Another T1-T4 test is already running. Run the battery serially.');
		}

		$this->serialLockHandle = $handle;
	}

	private function releaseSerialLock(): void
	{
		if (is_resource($this->serialLockHandle)) {
			flock($this->serialLockHandle, LOCK_UN);
			fclose($this->serialLockHandle);
		}

		$this->serialLockHandle = null;
	}

	private function createProbeTables(): void
	{
		$connection = $this->requireConnection();

		$connection->statement('DROP TABLE IF EXISTS probe_checkout_attempts');
		$connection->statement('DROP TABLE IF EXISTS probe_reservation_requests');

		$connection->statement(
			'CREATE TABLE probe_reservation_requests ('
			. 'id CHAR(36) NOT NULL, '
			. 'expires_at DATETIME(6) NOT NULL, '
			. 'outcome VARCHAR(24) NULL, '
			. 'created_at DATETIME(6) NOT NULL, '
			. 'PRIMARY KEY (id)'
			. ') ENGINE=InnoDB'
		);

		$connection->statement(
			'CREATE TABLE probe_checkout_attempts ('
			. 'id CHAR(36) NOT NULL, '
			. 'status VARCHAR(24) NOT NULL, '
			. 'reservation_state VARCHAR(24) NOT NULL, '
			. 'closing_reason VARCHAR(24) NULL, '
			. 'reservation_release_reason VARCHAR(24) NULL, '
			. 'reservation_deadline DATETIME(6) NOT NULL, '
			. 'reservation_resolved_at DATETIME(6) NULL, '
			. 'lease_token CHAR(36) NOT NULL, '
			. 'updated_at DATETIME(6) NOT NULL, '
			. 'PRIMARY KEY (id)'
			. ') ENGINE=InnoDB'
		);

		foreach (['probe_reservation_requests', 'probe_checkout_attempts'] as $table) {
			$row = $connection->selectOne(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
				[$table]
			);
			self::assertNotNull($row);
			self::assertSame('InnoDB', $row->ENGINE ?? null, sprintf('%s must use InnoDB.', $table));
		}
	}

	private function dropProbeTables(): void
	{
		$connection = $this->connection ?? DB::connection();

		$connection->statement('DROP TABLE IF EXISTS probe_checkout_attempts');
		$connection->statement('DROP TABLE IF EXISTS probe_reservation_requests');
	}

	protected function prepareForFork(): void
	{
		DB::purge();
		$this->connection = null;
	}

	protected function reconnectParent(): int
	{
		$this->connection = DB::reconnect();

		return $this->connectionId($this->requireConnection());
	}

	protected function connectionId(Connection $connection): int
	{
		$row = $connection->selectOne('SELECT CONNECTION_ID() AS id');

		if (!is_object($row) || !isset($row->id) || !is_numeric($row->id)) {
			throw new RuntimeException('The MySQL connection identifier could not be read.');
		}

		return (int) $row->id;
	}

	/**
	 * @param callable(CoordinationWorker): void $operation
	 */
	protected function forkWorker(callable $operation): int
	{
		[$parentSocket, $childSocket] = $this->socketPair();
		$pid = pcntl_fork();

		if ($pid === -1) {
			$this->fail('The coordination worker could not be forked.');
		}

		if ($pid === 0) {
			fclose($parentSocket);

			try {
				DB::purge();
				DB::reconnect();
				$connection = DB::connection();
				$connectionId = $this->connectionId($connection);
				$this->writeJson($childSocket, ['event' => 'ready', 'connectionId' => $connectionId]);

				$operation(new CoordinationWorker($connection, $childSocket, $connectionId));
			} catch (Throwable $error) {
				try {
					$this->writeJson($childSocket, [
						'event' => 'error',
						'error' => $error::class,
						'message' => $error->getMessage(),
					]);
				} catch (Throwable) {
					// The parent will see the worker exit without a result.
				}

				fclose($childSocket);
				exit(1);
			}

			fclose($childSocket);
			exit(0);
		}

		fclose($childSocket);
		$this->workers[$pid] = $parentSocket;

		return $pid;
	}

	protected function awaitReady(int $pid, float $timeout = 10.0): int
	{
		$message = $this->readJson($pid, $timeout);

		if (($message['event'] ?? null) !== 'ready') {
			$this->fail(sprintf('The coordination worker <%d> did not announce itself as ready.', $pid));
		}

		$connectionId = $message['connectionId'] ?? null;

		if (!is_int($connectionId) || $connectionId <= 0) {
			$this->fail(sprintf('The coordination worker <%d> reported an invalid connection identifier.', $pid));
		}

		return $connectionId;
	}

	/**
	 * @param array<string, mixed> $message
	 */
	protected function sendCommand(int $pid, array $message): void
	{
		$this->writeJson($this->workerSocket($pid), $message);
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function awaitEvent(int $pid, string $event, float $timeout = 30.0): array
	{
		$deadline = microtime(true) + $timeout;

		while (true) {
			$remaining = $deadline - microtime(true);

			if ($remaining <= 0) {
				$this->fail(sprintf('The coordination worker <%d> did not emit <%s> in time.', $pid, $event));
			}

			$message = $this->readJson($pid, $remaining);
			$name = $message['event'] ?? null;

			if ($name === 'error') {
				$this->fail(sprintf(
					'The coordination worker <%d> failed: %s',
					$pid,
					is_string($message['message'] ?? null) ? $message['message'] : 'unknown error'
				));
			}

			if ($name === $event) {
				return $message;
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function awaitResult(int $pid, float $timeout = 60.0): array
	{
		$message = $this->awaitEvent($pid, 'result', $timeout);
		$this->closeWorker($pid);

		return $message;
	}

	protected function assertNoOutputFor(int $pid, float $seconds): void
	{
		$deadline = microtime(true) + $seconds;

		while (microtime(true) < $deadline) {
			$socket = $this->workerSocket($pid);
			$read = [$socket];
			$write = null;
			$except = null;
			$ready = stream_select($read, $write, $except, 0, 100000);

			if ($ready === false) {
				$this->fail(sprintf('The coordination worker <%d> socket could not be polled.', $pid));
			}

			if ($ready > 0) {
				$line = fgets($socket);
				$message = is_string($line) ? json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR) : null;
				$this->fail(sprintf(
					'The coordination worker <%d> produced output before the lock was released: %s',
					$pid,
					is_array($message) && is_string($message['message'] ?? null) ? $message['message'] : 'no message'
				));
			}

			usleep(50000);
		}
	}

	private function closeWorker(int $pid): void
	{
		$socket = $this->workerSocket($pid);
		fclose($socket);
		unset($this->workers[$pid]);

		$status = 0;
		pcntl_waitpid($pid, $status);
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

	/**
	 * @return resource
	 */
	private function workerSocket(int $pid): mixed
	{
		$socket = $this->workers[$pid] ?? null;

		if (!is_resource($socket)) {
			$this->fail(sprintf('The coordination worker <%d> is not registered.', $pid));
		}

		return $socket;
	}

	/**
	 * @return array{0: resource, 1: resource}
	 */
	private function socketPair(): array
	{
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

		if ($pair === false) {
			$this->fail('The coordination socket pair could not be created.');
		}

		return $pair;
	}

	/**
	 * @param resource $socket
	 * @param array<string, mixed> $message
	 */
	private function writeJson(mixed $socket, array $message): void
	{
		$encoded = json_encode($message, JSON_THROW_ON_ERROR) . "\n";

		if (fwrite($socket, $encoded) === false) {
			throw new RuntimeException('The coordination message could not be written.');
		}

		fflush($socket);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readJson(int $pid, float $timeout): array
	{
		$socket = $this->workerSocket($pid);
		$seconds = (int) $timeout;
		$microseconds = (int) (($timeout - $seconds) * 1_000_000);
		$read = [$socket];
		$write = null;
		$except = null;
		$ready = stream_select($read, $write, $except, $seconds, $microseconds);

		if ($ready === false) {
			$this->fail(sprintf('The coordination worker <%d> socket could not be polled.', $pid));
		}

		if ($ready === 0) {
			$this->fail(sprintf('The coordination worker <%d> did not respond in time.', $pid));
		}

		$line = fgets($socket);

		if (!is_string($line) || trim($line) === '') {
			$this->fail(sprintf('The coordination worker <%d> closed its channel.', $pid));
		}

		$message = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);

		if (!is_array($message)) {
			$this->fail(sprintf('The coordination worker <%d> returned an invalid message.', $pid));
		}

		/** @var array<string, mixed> $message */
		return $message;
	}

	/**
	 * Proves the effective isolation of the next transaction behaviourally. The
	 * session variable @@transaction_isolation does not reflect SET TRANSACTION.
	 */
	protected function assertEffectiveIsolation(string $expected = 'READ COMMITTED'): void
	{
		if (!in_array($expected, ['READ COMMITTED', 'REPEATABLE READ'], true)) {
			$this->fail('Unsupported isolation expectation.');
		}

		$config = config('database.connections.mysql');
		$dsn = sprintf(
			'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
			(string) $config['host'],
			(string) $config['port'],
			(string) $config['database']
		);
		$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

		$witness = new PDO($dsn, (string) $config['username'], (string) $config['password'], $options);
		$writer = new PDO($dsn, (string) $config['username'], (string) $config['password'], $options);
		$id = UuidMother::create();

		try {
			$witness->exec(sprintf('SET TRANSACTION ISOLATION LEVEL %s', $expected));
			$witness->beginTransaction();

			$before = $this->pdoCount($witness, $id);
			$writer->prepare(
				'INSERT INTO probe_reservation_requests (id, expires_at, outcome, created_at) '
				. 'VALUES (?, UTC_TIMESTAMP() + INTERVAL 60 SECOND, NULL, UTC_TIMESTAMP())'
			)->execute([$id]);
			$after = $this->pdoCount($witness, $id);

			$witness->rollBack();

			$expectedAfter = $expected === 'READ COMMITTED' ? 1 : 0;

			self::assertSame(0, $before);
			self::assertSame(
				$expectedAfter,
				$after,
				sprintf('The transaction did not behave as %s in the isolation witness.', $expected)
			);

			$this->evidence['isolation_witnesses'][] = [
				'expected' => $expected,
				'before' => $before,
				'after' => $after,
				'effective' => $expectedAfter === $after ? $expected : 'UNEXPECTED',
			];
		} finally {
			if ($witness->inTransaction()) {
				$witness->rollBack();
			}

			$writer->prepare('DELETE FROM probe_reservation_requests WHERE id = ?')->execute([$id]);
		}
	}

	private function pdoCount(PDO $connection, string $id): int
	{
		$statement = $connection->prepare('SELECT COUNT(*) FROM probe_reservation_requests WHERE id = ?');
		$statement->execute([$id]);

		return (int) $statement->fetchColumn();
	}

	protected function dbNow(Connection $connection): string
	{
		$row = $connection->selectOne('SELECT UTC_TIMESTAMP(6) AS now');

		if (!is_object($row) || !isset($row->now) || !is_string($row->now)) {
			throw new RuntimeException('The MySQL clock could not be read.');
		}

		return $row->now;
	}

	protected function addSeconds(Connection $connection, int $seconds): string
	{
		$row = $connection->selectOne(sprintf('SELECT UTC_TIMESTAMP(6) + INTERVAL %d SECOND AS at', $seconds));

		if (!is_object($row) || !isset($row->at) || !is_string($row->at)) {
			throw new RuntimeException('The MySQL deadline could not be computed.');
		}

		return $row->at;
	}

	protected function awaitDbAtLeast(Connection $connection, string $deadline, float $timeout = 30.0): string
	{
		$limit = microtime(true) + $timeout;

		do {
			$now = $this->dbNow($connection);

			if (strcmp($now, $deadline) >= 0) {
				return $now;
			}

			usleep(10000);
		} while (microtime(true) < $limit);

		$this->fail(sprintf('The MySQL clock did not reach <%s> in time.', $deadline));
	}

	protected function setLockWaitTimeout(Connection $connection, int $seconds): void
	{
		$connection->statement(sprintf('SET SESSION innodb_lock_wait_timeout = %d', $seconds));
	}

	/**
	 * A deadlock rolls the transaction back on the server while Laravel keeps
	 * reporting transactionLevel() > 0. Commit only if PDO still has an active
	 * transaction; otherwise reconnect so the stale counter is discarded.
	 */
	protected function settleTransaction(Connection $connection): void
	{
		if ($connection->transactionLevel() === 0) {
			return;
		}

		try {
			if ($connection->getPdo()->inTransaction()) {
				$connection->commit();

				return;
			}
		} catch (Throwable) {
			// Fall through and replace the stale connection.
		}

		DB::reconnect();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function lockWait(int $requestingConnectionId, string $table): ?array
	{
		// MySQL 8.0.32 reports BLOCKING_THREAD_ID (and data_locks.THREAD_ID) as
		// the requesting thread for this wait, so the blocker is identified by
		// its transaction id instead. Blocking transaction and blocking lock
		// transaction must match; the behavioural wait proves which session holds it.
		$row = $this->requireConnection()->selectOne(
			'SELECT rt.PROCESSLIST_ID AS requesting_connection, '
			. 'w.REQUESTING_ENGINE_TRANSACTION_ID AS requesting_transaction, '
			. 'w.BLOCKING_ENGINE_TRANSACTION_ID AS blocking_transaction, '
			. 'rl.ENGINE_TRANSACTION_ID AS requesting_lock_transaction, '
			. 'bl.ENGINE_TRANSACTION_ID AS blocking_lock_transaction, '
			. 'rl.OBJECT_SCHEMA AS object_schema, '
			. 'rl.OBJECT_NAME AS object_name, '
			. 'rl.INDEX_NAME AS index_name, '
			. 'rl.LOCK_TYPE AS lock_type, '
			. 'rl.LOCK_MODE AS requesting_mode, '
			. 'bl.LOCK_MODE AS blocking_mode, '
			. 'rl.LOCK_STATUS AS lock_status '
			. 'FROM performance_schema.data_lock_waits w '
			. 'JOIN performance_schema.data_locks rl ON rl.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID '
			. 'JOIN performance_schema.data_locks bl ON bl.ENGINE_LOCK_ID = w.BLOCKING_ENGINE_LOCK_ID '
			. 'JOIN performance_schema.threads rt ON rt.THREAD_ID = w.REQUESTING_THREAD_ID '
			. 'WHERE rt.PROCESSLIST_ID = ? '
			. 'AND rl.OBJECT_SCHEMA = DATABASE() '
			. 'AND rl.OBJECT_NAME = ? '
			. "AND rl.LOCK_TYPE = 'RECORD' "
			. "AND rl.LOCK_STATUS = 'WAITING' "
			. 'LIMIT 1',
			[$requestingConnectionId, $table]
		);

		if ($row === null) {
			return null;
		}

		return (array) $row;
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function awaitLockWait(int $requestingConnectionId, string $table, float $timeout = 10.0): array
	{
		$limit = microtime(true) + $timeout;

		do {
			$wait = $this->lockWait($requestingConnectionId, $table);

			if ($wait !== null) {
				self::assertSame(
					$wait['blocking_transaction'],
					$wait['blocking_lock_transaction'],
					'The blocking transaction does not match the transaction of the blocking engine lock.'
				);
				$wait['first_seen_at'] = $this->dbNow($this->requireConnection());

				return $wait;
			}

			usleep(10000);
		} while (microtime(true) < $limit);

		$this->fail(sprintf(
			'The connection <%d> did not enter a row-lock wait on %s.',
			$requestingConnectionId,
			$table
		));
	}

	protected function assertNoLockWait(int $requestingConnectionId, string $table): void
	{
		self::assertNull($this->lockWait($requestingConnectionId, $table));
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	protected function grantedRecordLocks(string $table): array
	{
		$rows = $this->requireConnection()->select(
			'SELECT ENGINE_TRANSACTION_ID AS transaction_id, INDEX_NAME AS index_name, '
			. 'LOCK_TYPE AS lock_type, LOCK_MODE AS lock_mode, LOCK_STATUS AS lock_status, LOCK_DATA AS lock_data '
			. 'FROM performance_schema.data_locks '
			. "WHERE OBJECT_SCHEMA = DATABASE() AND OBJECT_NAME = ? AND LOCK_TYPE = 'RECORD' AND LOCK_STATUS = 'GRANTED'",
			[$table]
		);

		return array_map(static fn (object $row): array => (array) $row, $rows);
	}

	protected function insertProbeRequest(string $id, string $expiresAt, ?string $outcome = null): void
	{
		$this->trackProbeRequest($id);
		$this->requireConnection()->table('probe_reservation_requests')->insert([
			'id' => $id,
			'expires_at' => $expiresAt,
			'outcome' => $outcome,
			'created_at' => $this->dbNow($this->requireConnection()),
		]);
	}

	protected function insertProbeAttempt(
		string $id,
		string $status,
		string $reservationState,
		string $deadline,
		string $leaseToken,
		?string $closingReason = null,
		?string $releaseReason = null
	): void {
		$this->trackProbeAttempt($id);
		$this->requireConnection()->table('probe_checkout_attempts')->insert([
			'id' => $id,
			'status' => $status,
			'reservation_state' => $reservationState,
			'closing_reason' => $closingReason,
			'reservation_release_reason' => $releaseReason,
			'reservation_deadline' => $deadline,
			'reservation_resolved_at' => null,
			'lease_token' => $leaseToken,
			'updated_at' => $this->dbNow($this->requireConnection()),
		]);
	}

	protected function insertStockItem(string $id, string $productId, int $onHand): void
	{
		$now = $this->dbNow($this->requireConnection());
		$this->trackStockItem($id);
		$this->requireConnection()->table('inventory_stock_items')->insert([
			'id' => $id,
			'product_id' => $productId,
			'on_hand' => $onHand,
			'reserved' => 0,
			'created_at' => $now,
			'updated_at' => $now,
		]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function attemptRow(string $id): ?array
	{
		$row = $this->requireConnection()->table('probe_checkout_attempts')->where('id', $id)->first();

		return $row === null ? null : (array) $row;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function requestRow(string $id): ?array
	{
		$row = $this->requireConnection()->table('probe_reservation_requests')->where('id', $id)->first();

		return $row === null ? null : (array) $row;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	protected function stockRow(string $id): ?array
	{
		$row = $this->requireConnection()->table('inventory_stock_items')->where('id', $id)->first();

		return $row === null ? null : (array) $row;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	protected function reservationRows(string $stockItemId): array
	{
		return $this->requireConnection()->table('inventory_stock_reservations')
			->where('stock_item_id', $stockItemId)
			->orderBy('id')
			->get()
			->map(static fn (object $row): array => (array) $row)
			->all();
	}

	protected function outboxCount(string $aggregateId): int
	{
		return $this->requireConnection()->table('outbox')->where('aggregate_id', $aggregateId)->count();
	}

	protected function trackProbeRequest(string $id): void
	{
		$this->probeRequestIds[] = $id;
	}

	protected function trackProbeAttempt(string $id): void
	{
		$this->probeAttemptIds[] = $id;
	}

	protected function trackStockItem(string $id): void
	{
		$this->stockItemIds[] = $id;
	}

	protected function trackReservation(string $id): void
	{
		$this->reservationIds[] = $id;
	}

	protected function trackOutbox(string $aggregateId): void
	{
		$this->outboxAggregateIds[] = $aggregateId;
	}

	/**
	 * Reference implementation of the reservation protocol P in Block 01 §1.4.
	 * It is test-only: it proves the design's locking and clock ordering, not a
	 * production adapter.
	 *
	 * @param callable(): void|null $afterRequestInserted
	 * @return array<string, mixed>
	 */
	protected function runReservationProtocol(
		Connection $connection,
		string $requestId,
		string $expiresAt,
		string $stockItemId,
		string $orderId,
		string $reservationId,
		int $quantity,
		bool $commit = true,
		?callable $afterRequestInserted = null
	): array {
		$connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$connection->beginTransaction();

		try {
			$tPre = $this->dbNow($connection);
			$this->trackProbeRequest($requestId);

			$connection->table('probe_reservation_requests')->insert([
				'id' => $requestId,
				'expires_at' => $expiresAt,
				'outcome' => null,
				'created_at' => $tPre,
			]);

			if ($afterRequestInserted !== null) {
				$afterRequestInserted();
			}

			$stock = $connection->selectOne('SELECT id FROM inventory_stock_items WHERE id = ? FOR UPDATE', [$stockItemId]);

			if ($stock === null) {
				throw new RuntimeException(sprintf('The stock item <%s> was not found.', $stockItemId));
			}

			// The first statement after the lock acquisition is the deadline
			// check. It must not be part of the statement that waited for the lock.
			$tCheck = $this->dbNow($connection);
			$outcome = strcmp($tCheck, $expiresAt) >= 0 ? 'DEADLINE_PASSED' : 'RESERVED';

			if ($outcome === 'DEADLINE_PASSED') {
				$connection->table('probe_reservation_requests')
					->where('id', $requestId)
					->update(['outcome' => $outcome]);
			} else {
				$connection->table('inventory_stock_reservations')->insert([
					'id' => $reservationId,
					'stock_item_id' => $stockItemId,
					'order_id' => $orderId,
					'quantity' => $quantity,
					'status' => 'active',
					'created_at' => $tCheck,
					'updated_at' => $tCheck,
				]);
				$connection->statement(
					'UPDATE inventory_stock_items SET reserved = reserved + ?, updated_at = ? WHERE id = ?',
					[$quantity, $tCheck, $stockItemId]
				);
			}

			if ($commit) {
				$connection->commit();
			} else {
				$connection->rollBack();
			}

			return [
				'outcome' => $outcome,
				't_pre' => $tPre,
				't_check' => $tCheck,
				'expires_at' => $expiresAt,
				'committed' => $commit,
				'configured_isolation' => 'REPEATABLE READ',
			];
		} catch (Throwable $error) {
			if ($connection->transactionLevel() > 0) {
				$connection->rollBack();
			}

			throw $error;
		}
	}

	/**
	 * Reference implementation of the blocking absence read in Block 01 §1.4
	 * and §2.2. t0 is captured immediately before the FOR SHARE statement.
	 *
	 * @return array<string, mixed>
	 */
	protected function runAbsenceRead(
		Connection $connection,
		string $requestId,
		string $expiresAt,
		int $lockWaitTimeout = 30
	): array {
		$this->setLockWaitTimeout($connection, $lockWaitTimeout);
		$connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
		$connection->beginTransaction();

		try {
			$t0 = $this->dbNow($connection);
			$startedAt = microtime(true);
			$row = $connection->selectOne('SELECT id FROM probe_reservation_requests WHERE id = ? FOR SHARE', [$requestId]);
			$elapsed = microtime(true) - $startedAt;
			$tCompleted = $this->dbNow($connection);

			$connection->commit();

			return [
				'found' => $row !== null,
				't0' => $t0,
				't_completed' => $tCompleted,
				'elapsed_seconds' => $elapsed,
				'expires_at' => $expiresAt,
				'stable' => $row === null && strcmp($t0, $expiresAt) >= 0,
				'lock_wait_timeout' => $lockWaitTimeout,
				'configured_isolation' => 'READ COMMITTED',
			];
		} catch (Throwable $error) {
			if ($connection->transactionLevel() > 0) {
				$connection->rollBack();
			}

			throw $error;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function serverInfo(Connection $connection): array
	{
		$row = $connection->selectOne(
			'SELECT @@version AS version, @@innodb_version AS innodb_version, @@server_uuid AS server_uuid'
		);

		return $row === null ? [] : (array) $row;
	}

	protected function record(string $key, mixed $value): void
	{
		$this->evidence[$key] = $value;
	}

	private function captureFinalState(): void
	{
		$connection = $this->connection ?? DB::connection();
		$state = [];

		try {
			$state['probe_reservation_requests'] = $this->rowsByIds(
				$connection,
				'probe_reservation_requests',
				$this->probeRequestIds
			);
			$state['probe_checkout_attempts'] = $this->rowsByIds($connection, 'probe_checkout_attempts', $this->probeAttemptIds);
			$state['inventory_stock_items'] = $this->rowsByIds($connection, 'inventory_stock_items', $this->stockItemIds);
			$state['inventory_stock_reservations'] = $connection->table('inventory_stock_reservations')
				->whereIn('stock_item_id', $this->stockItemIds ?: [''])
				->orderBy('id')
				->get()
				->map(static fn (object $row): array => (array) $row)
				->all();
			$state['outbox_for_tracked_aggregates'] = $connection->table('outbox')
				->whereIn('aggregate_id', array_merge($this->stockItemIds, $this->outboxAggregateIds) ?: [''])
				->count();
		} catch (Throwable $error) {
			$state['error'] = $error::class . ': ' . $error->getMessage();
		}

		$this->evidence['final_state'] = $state;
	}

	/**
	 * @param list<string> $ids
	 * @return list<array<string, mixed>>
	 */
	private function rowsByIds(Connection $connection, string $table, array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		return $connection->table($table)
			->whereIn('id', $ids)
			->orderBy('id')
			->get()
			->map(static fn (object $row): array => (array) $row)
			->all();
	}

	private function cleanFixtures(): void
	{
		$connection = $this->requireConnection();

		if ($this->outboxAggregateIds !== []) {
			$connection->table('outbox')->whereIn('aggregate_id', $this->outboxAggregateIds)->delete();
		}

		if ($this->reservationIds !== []) {
			$connection->table('inventory_stock_reservations')->whereIn('id', $this->reservationIds)->delete();
		}

		if ($this->stockItemIds !== []) {
			$connection->table('inventory_stock_reservations')
				->whereIn('stock_item_id', $this->stockItemIds)
				->delete();
		}

		if ($this->probeRequestIds !== []) {
			$connection->table('probe_reservation_requests')->whereIn('id', $this->probeRequestIds)->delete();
		}

		if ($this->probeAttemptIds !== []) {
			$connection->table('probe_checkout_attempts')->whereIn('id', $this->probeAttemptIds)->delete();
		}

		if ($this->stockItemIds !== []) {
			$connection->table('inventory_stock_items')->whereIn('id', $this->stockItemIds)->delete();
		}
	}

	private function writeEvidence(): void
	{
		if ($this->evidenceDirectory === null) {
			return;
		}

		$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->name()) ?? 'evidence';
		$path = $this->evidenceDirectory . '/' . $name . '.json';

		try {
			$encoded = json_encode($this->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			return;
		}

		@file_put_contents($path, $encoded . PHP_EOL);
	}

	protected function requireConnection(): Connection
	{
		if ($this->connection === null) {
			$this->connection = DB::connection();
		}

		return $this->connection;
	}
}
