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

	/** @var array<string, true> */
	private array $isolationWitnessesRecorded = [];

	/**
	 * Initial state of every fixture touched by this test, captured before the
	 * row is inserted. Cleanup is verified against these values, not only
	 * against global counters.
	 *
	 * @var list<array{table: string, id: string, existed_before: bool, before: array<string, mixed>|null}>
	 */
	private array $fixtureLifecycle = [];

	/** @var array<string, int> */
	private array $baselineCounts = [];

	/** @var array<int, int> */
	private array $workerConnectionIds = [];

	/** @var list<array<string, mixed>> */
	private array $cleanupLog = [];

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
		$this->workers = [];
		$this->isolationWitnessesRecorded = [];
		$this->fixtureLifecycle = [];
		$this->baselineCounts = [];
		$this->workerConnectionIds = [];
		$this->cleanupLog = [];

		$this->evidenceDirectory = getenv('T1T4_EVIDENCE_DIR') ?: '/tmp/opencode/t1t4-evidence';

		if (!is_dir($this->evidenceDirectory) && !mkdir($this->evidenceDirectory, 0700, true) && !is_dir(
			$this->evidenceDirectory
		)) {
			$this->fail('The T1-T4 evidence directory could not be created.');
		}

		$this->acquireSerialLock();

		try {
			$this->evidence = [
				'test' => $this->name(),
				'php' => PHP_VERSION,
				'mysql' => $this->serverInfo($this->connection),
				'started_at' => gmdate('c'),
				'isolation_witnesses' => [],
				'isolation_model' => [
					'actor_effective_demonstrated' => false,
					'witness_is_external' => true,
					'note' => 'The behavioural witness uses independent PDO sessions and proves server semantics only; '
						. 'it does not prove the effective isolation of the actor connection.',
				],
				'actor_isolation_effective_demonstrated' => false,
			];

			$this->createProbeTables();
			$this->baselineCounts = $this->globalCounts();
			$this->recordIsolationWitnesses();
		} catch (Throwable $error) {
			// A setUp failure skips tearDown: drop the probe tables and release
			// the serial lock here so the next scenario can still start.
			try {
				$this->dropProbeTables();
			} catch (Throwable) {
				// The initialization failure is the relevant one; keep it.
			}

			$this->releaseSerialLock();

			throw $error;
		}
	}

	protected function tearDown(): void
	{
		$cleanupError = null;

		try {
			$this->terminateWorkers();
			$this->awaitWorkerConnectionsGone();

			if ($this->connection === null) {
				$this->connection = DB::connection();
			}

			// Cleanup must fail fast instead of waiting on a leftover metadata
			// or row lock held by a killed worker.
			$this->connection->statement('SET SESSION lock_wait_timeout = 5');

			$this->settleTransaction($this->connection);

			$this->captureFinalState();
			$this->verifyFixturesCleanup();
			$this->assertNoProbeLocks();
			$this->dropProbeTables();
		} catch (Throwable $error) {
			$cleanupError = $error;
			$this->evidence['cleanup_error'] = [
				'class' => $error::class,
				'message' => $error->getMessage(),
			];
		} finally {
			$this->evidence['cleanup'] = $this->cleanupLog;
			$this->evidence['finished_at'] = gmdate('c');

			// Release the lock before writing: a failure to write the evidence
			// must not leave the serial lock held by this process.
			$this->releaseSerialLock();

			try {
				$this->writeEvidence();
			} finally {
				parent::tearDown();
			}
		}

		if ($cleanupError !== null) {
			throw $cleanupError;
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

		// A metadata-lock wait must fail fast instead of hanging the battery.
		$connection->statement('SET SESSION lock_wait_timeout = 5');

		try {
			$connection->statement('DROP TABLE IF EXISTS probe_checkout_attempts');
			$connection->statement('DROP TABLE IF EXISTS probe_reservation_requests');
		} catch (Throwable $error) {
			$this->cleanupLog[] = [
				'phase' => 'drop_probe_tables',
				'ok' => false,
				'error' => $error::class . ': ' . $error->getMessage(),
			];

			throw $error;
		}

		$this->cleanupLog[] = ['phase' => 'drop_probe_tables', 'ok' => true];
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

		$this->workerConnectionIds[$pid] = $connectionId;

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

			$this->cleanupLog[] = [
				'phase' => 'terminate_worker',
				'pid' => $pid,
				'connection_id' => $this->workerConnectionIds[$pid] ?? null,
				'killed' => $waited === 0,
				'ok' => true,
			];
		}

		$this->workers = [];
	}

	/**
	 * A killed worker keeps its MySQL session until the socket is torn down. The
	 * battery must not DROP the probe tables while one of those sessions still
	 * holds a metadata or row lock, so the parent waits for them to disappear.
	 */
	private function awaitWorkerConnectionsGone(): void
	{
		if ($this->workerConnectionIds === []) {
			return;
		}

		$ids = array_values(array_unique($this->workerConnectionIds));
		$deadline = microtime(true) + 5.0;

		do {
			$remaining = $this->requireConnection()->select(
				'SELECT PROCESSLIST_ID AS id FROM performance_schema.threads WHERE PROCESSLIST_ID IN ('
				. implode(',', array_fill(0, count($ids), '?'))
				. ')',
				$ids
			);

			if ($remaining === []) {
				$this->cleanupLog[] = ['phase' => 'worker_connections_gone', 'connection_ids' => $ids, 'ok' => true];

				return;
			}

			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->cleanupLog[] = [
			'phase' => 'worker_connections_gone',
			'connection_ids' => $ids,
			'ok' => false,
		];

		throw new RuntimeException(sprintf(
			'The worker connections <%s> did not disappear before the cleanup barrier.',
			implode(', ', array_map(static fn (int $id): string => (string) $id, $ids))
		));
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
	 * Behavioural witness executed once per scenario and per isolation level.
	 * It uses independent PDO sessions, so it proves server semantics only: it
	 * does not prove the effective isolation of the actor connection.
	 */
	private function recordIsolationWitnesses(): void
	{
		$this->assertEffectiveIsolation('READ COMMITTED');
		$this->assertEffectiveIsolation('REPEATABLE READ');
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

		if (isset($this->isolationWitnessesRecorded[$expected])) {
			return;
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
		$statements = [];

		try {
			$sessionStatement = $witness->query('SELECT @@transaction_isolation');
			$sessionIsolation = $sessionStatement === false ? 'unknown' : (string) $sessionStatement->fetchColumn();
			$statements[] = 'SELECT @@transaction_isolation';

			$setTransaction = sprintf('SET TRANSACTION ISOLATION LEVEL %s', $expected);
			$witness->exec($setTransaction);
			$statements[] = $setTransaction;

			$witness->beginTransaction();
			$statements[] = 'BEGIN';

			$before = $this->pdoCount($witness, $id);
			$statements[] = 'SELECT COUNT(*) FROM probe_reservation_requests WHERE id = ?';

			$writer->prepare(
				'INSERT INTO probe_reservation_requests (id, expires_at, outcome, created_at) '
				. 'VALUES (?, UTC_TIMESTAMP() + INTERVAL 60 SECOND, NULL, UTC_TIMESTAMP())'
			)->execute([$id]);
			$statements[] = 'INSERT probe_reservation_requests (independent autocommit session)';

			$after = $this->pdoCount($witness, $id);
			$statements[] = 'SELECT COUNT(*) FROM probe_reservation_requests WHERE id = ?';

			$observedAt = $this->dbNow($this->requireConnection());
			$connectionStatement = $witness->query('SELECT CONNECTION_ID()');
			$witnessConnectionId = $connectionStatement === false ? 0 : (int) $connectionStatement->fetchColumn();

			$witness->rollBack();
			$statements[] = 'ROLLBACK';

			$expectedAfter = $expected === 'READ COMMITTED' ? 1 : 0;

			self::assertSame(0, $before);
			self::assertSame(
				$expectedAfter,
				$after,
				sprintf('The transaction did not behave as %s in the isolation witness.', $expected)
			);

			$this->evidence['isolation_witnesses'][] = [
				'kind' => 'external_pdo_session',
				'scope' => 'server_semantics',
				'proves' => sprintf('the server honours SET TRANSACTION ISOLATION LEVEL %s on independent sessions', $expected),
				'does_not_prove' => 'the effective isolation of the actor connection',
				'expected' => $expected,
				'before' => $before,
				'after' => $after,
				'effective' => $expectedAfter === $after ? $expected : 'UNEXPECTED',
				'witness_connection_id' => $witnessConnectionId,
				'session_reported_isolation' => $sessionIsolation,
				'observed_at' => $observedAt,
				'statements' => $statements,
			];

			$this->isolationWitnessesRecorded[$expected] = true;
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
			. 'bt.PROCESSLIST_ID AS blocking_connection, '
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
			. 'LEFT JOIN performance_schema.threads bt ON bt.THREAD_ID = bl.THREAD_ID '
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
		$this->registerFixture('probe_reservation_requests', $id);
		$this->probeRequestIds[] = $id;
	}

	protected function trackProbeAttempt(string $id): void
	{
		$this->registerFixture('probe_checkout_attempts', $id);
		$this->probeAttemptIds[] = $id;
	}

	protected function trackStockItem(string $id): void
	{
		$this->registerFixture('inventory_stock_items', $id);
		$this->stockItemIds[] = $id;
	}

	protected function trackReservation(string $id): void
	{
		$this->registerFixture('inventory_stock_reservations', $id);
		$this->reservationIds[] = $id;
	}

	private function registerFixture(string $table, string $id): void
	{
		foreach ($this->fixtureLifecycle as $fixture) {
			if ($fixture['table'] === $table && $fixture['id'] === $id) {
				return;
			}
		}

		$row = $this->requireConnection()->table($table)->where('id', $id)->first();

		$this->fixtureLifecycle[] = [
			'table' => $table,
			'id' => $id,
			'existed_before' => $row !== null,
			'before' => $row === null ? null : (array) $row,
		];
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
	 * Reference implementation of the Orders-side post-lock `decision_time`
	 * protocol (Block 01 §2.4, B42/B49). It is test-only.
	 *
	 * Order: BEGIN, SELECT ... FOR UPDATE (this is where the waiter blocks),
	 * post-lock clock observation, independent decision_time read, conditional
	 * UPDATE with the pre-fork guards and `reservation_deadline <= decision_time`,
	 * COMMIT. The UPDATE never evaluates UTC_TIMESTAMP().
	 *
	 * @param array{status: string, reservation_state: string, closing_reason: string|null, lease_token: string, reservation_deadline: string} $expected
	 * @return array<string, mixed>
	 */
	protected function runExpiredGuardProtocol(
		Connection $connection,
		string $attemptId,
		array $expected,
		string $targetState,
		?string $targetReleaseReason
	): array {
		$this->setLockWaitTimeout($connection, 30);
		$connection->beginTransaction();

		$guardSql = 'UPDATE probe_checkout_attempts SET status = ?, reservation_state = ?, closing_reason = ?, '
			. 'reservation_release_reason = ?, reservation_resolved_at = ?, updated_at = ? '
			. 'WHERE id = ? AND status = ? AND reservation_state = ? AND closing_reason <=> ? '
			. 'AND lease_token = ? AND reservation_deadline <= ?';

		try {
			$locked = $connection->selectOne(
				'SELECT id, status, reservation_state, closing_reason, reservation_release_reason, '
				. 'reservation_deadline, reservation_resolved_at, lease_token, updated_at '
				. 'FROM probe_checkout_attempts WHERE id = ? FOR UPDATE',
				[$attemptId]
			);

			// First statement after the lock returns: evidence only. It is an
			// upper bound of the acquisition instant, not that instant.
			$postLockObservedAt = $this->dbNow($connection);

			// Independent decision read; this is the only clock that decides.
			$decisionTime = $this->dbNow($connection);

			$rowsAffected = $connection->update($guardSql, [
				'Expired',
				$targetState,
				'deadline',
				$targetReleaseReason,
				$decisionTime,
				$decisionTime,
				$attemptId,
				$expected['status'],
				$expected['reservation_state'],
				$expected['closing_reason'],
				$expected['lease_token'],
				$decisionTime,
			]);

			$connection->commit();

			return [
				'post_lock_observed_at' => $postLockObservedAt,
				'decision_time' => $decisionTime,
				'rows_affected' => $rowsAffected,
				'guard_sql' => $guardSql,
				'expected_guards' => $expected,
				'locked_row_before' => $locked === null ? null : (array) $locked,
				'target_state' => $targetState,
				'target_release_reason' => $targetReleaseReason,
			];
		} catch (Throwable $error) {
			$this->settleTransaction($connection);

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

	/**
	 * Deletes the tracked fixtures and verifies the restoration per row, not
	 * only through global counters.
	 */
	private function verifyFixturesCleanup(): void
	{
		$connection = $this->requireConnection();
		$countsBeforeCleanup = $this->globalCounts();

		$this->cleanFixtures();

		$countsAfterCleanup = $this->globalCounts();
		$entries = [];
		$restored = true;

		foreach ($this->fixtureLifecycle as $fixture) {
			$row = $connection->table($fixture['table'])->where('id', $fixture['id'])->first();
			$row = $row === null ? null : (array) $row;
			$ok = $fixture['existed_before'] ? $row === $fixture['before'] : $row === null;

			$entries[] = [
				'table' => $fixture['table'],
				'id' => $fixture['id'],
				'existed_before' => $fixture['existed_before'],
				'restored' => $ok,
				'after' => $row,
			];

			$restored = $restored && $ok;
		}

		$countsRestored = $countsAfterCleanup === $this->baselineCounts;

		$this->evidence['fixtures'] = [
			'restored' => $restored,
			'entries' => $entries,
		];

		$this->evidence['counts'] = [
			'baseline' => $this->baselineCounts,
			'before_cleanup' => $countsBeforeCleanup,
			'after_cleanup' => $countsAfterCleanup,
			'restored' => $countsRestored,
		];

		$this->cleanupLog[] = [
			'phase' => 'fixtures',
			'ok' => $restored && $countsRestored,
			'restored_rows' => $restored,
			'restored_counts' => $countsRestored,
		];

		if (!$restored) {
			throw new RuntimeException('The tracked fixtures were not restored to their initial state.');
		}

		if (!$countsRestored) {
			throw new RuntimeException(sprintf(
				'The global counts were not restored: baseline <%s>, after cleanup <%s>.',
				json_encode($this->baselineCounts, JSON_THROW_ON_ERROR),
				json_encode($countsAfterCleanup, JSON_THROW_ON_ERROR)
			));
		}
	}

	/**
	 * @return array<string, int>
	 */
	private function globalCounts(): array
	{
		$connection = $this->requireConnection();

		return [
			'inventory_stock_items' => (int) $connection->table('inventory_stock_items')->count(),
			'inventory_stock_reservations' => (int) $connection->table('inventory_stock_reservations')->count(),
			'outbox' => (int) $connection->table('outbox')->count(),
		];
	}

	/**
	 * @return list<array{processlist_id: int, user: string}>
	 */
	private function probeLocks(): array
	{
		$rows = $this->requireConnection()->select(
			'SELECT DISTINCT t.PROCESSLIST_ID AS processlist_id, t.PROCESSLIST_USER AS user '
			. 'FROM performance_schema.data_locks l '
			. 'JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID '
			. 'WHERE l.OBJECT_SCHEMA = DATABASE() '
			. "AND l.OBJECT_NAME IN ('probe_reservation_requests', 'probe_checkout_attempts')"
		);

		return array_map(static fn (object $row): array => [
			'processlist_id' => (int) $row->processlist_id,
			'user' => (string) $row->user,
		], $rows);
	}

	/**
	 * No probe lock may survive the test. Locks held by a connection registered
	 * by this test are killed after checking user and ownership; any other lock
	 * aborts the cleanup instead of being killed blindly.
	 */
	private function assertNoProbeLocks(): void
	{
		$deadline = microtime(true) + 5.0;

		do {
			$locks = $this->probeLocks();

			if ($locks === []) {
				$this->cleanupLog[] = ['phase' => 'probe_locks', 'ok' => true];

				return;
			}

			$foreign = array_values(array_filter(
				$locks,
				fn (array $lock): bool => !in_array($lock['processlist_id'], $this->workerConnectionIds, true)
			));

			if ($foreign !== []) {
				$this->cleanupLog[] = ['phase' => 'probe_locks', 'ok' => false, 'foreign' => $foreign];

				throw new RuntimeException(sprintf(
					'Residual probe locks are held by unregistered connections: %s.',
					json_encode($foreign, JSON_THROW_ON_ERROR)
				));
			}

			$this->killRegisteredWorkerLocks($locks);
			usleep(10000);
		} while (microtime(true) < $deadline);

		$this->cleanupLog[] = ['phase' => 'probe_locks', 'ok' => false, 'locks' => $this->probeLocks()];

		throw new RuntimeException('The probe tables are still locked after the cleanup barrier.');
	}

	/**
	 * @param list<array{processlist_id: int, user: string}> $locks
	 */
	private function killRegisteredWorkerLocks(array $locks): void
	{
		$row = $this->requireConnection()->selectOne("SELECT SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS user");
		$expectedUser = $row === null ? null : (string) $row->user;

		foreach ($locks as $lock) {
			if (!in_array($lock['processlist_id'], $this->workerConnectionIds, true)) {
				throw new RuntimeException(sprintf(
					'Refusing to kill connection <%d>: it does not belong to a worker of this test.',
					$lock['processlist_id']
				));
			}

			if ($expectedUser === null || $lock['user'] !== $expectedUser) {
				throw new RuntimeException(sprintf(
					'Refusing to kill connection <%d>: unexpected user <%s>.',
					$lock['processlist_id'],
					$lock['user']
				));
			}

			$this->requireConnection()->statement('KILL CONNECTION ' . $lock['processlist_id']);

			$this->cleanupLog[] = [
				'phase' => 'kill_worker_connection',
				'connection_id' => $lock['processlist_id'],
				'ok' => true,
			];
		}
	}

	/**
	 * InnoDB transaction identifier of the granted record lock that the given
	 * session holds on the given probe table. The testing user is not granted
	 * the PROCESS privilege, so information_schema.innodb_trx cannot be used;
	 * the lock itself is the only available attribution source. A missing row
	 * means the connection does not own a granted lock there, never that the
	 * blocker identity is unknown.
	 */
	protected function grantedTransactionId(int $connectionId, string $table): string
	{
		$row = $this->requireConnection()->selectOne(
			'SELECT DISTINCT l.ENGINE_TRANSACTION_ID AS transaction_id '
			. 'FROM performance_schema.data_locks l '
			. 'JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID '
			. 'WHERE t.PROCESSLIST_ID = ? '
			. 'AND l.OBJECT_SCHEMA = DATABASE() '
			. 'AND l.OBJECT_NAME = ? '
			. "AND l.LOCK_TYPE = 'RECORD' "
			. "AND l.LOCK_STATUS = 'GRANTED' "
			. 'LIMIT 1',
			[$connectionId, $table]
		);

		$transactionId = $row->transaction_id ?? null;

		if (!is_string($transactionId) && !is_int($transactionId)) {
			throw new RuntimeException(sprintf(
				'The connection <%d> holds no granted record lock on %s.',
				$connectionId,
				$table
			));
		}

		return (string) $transactionId;
	}

	/**
	 * Proves that an observed wait belongs to the expected requesting session
	 * and that it is blocked by the expected holder, not merely to a wait on
	 * the same table.
	 *
	 * The holder transaction, resolved from the holder's own granted lock, is
	 * the authoritative identity: MySQL 8.0.32 can report the requesting
	 * thread as the blocking thread, so a server-attributed blocking
	 * connection is only accepted when it names the holder; the documented
	 * misattribution and a null attribution fall back to the transaction id.
	 * Any other connection is rejected.
	 *
	 * @param array<string, mixed> $wait
	 */
	protected function assertBlockerIdentity(
		array $wait,
		int $requestingConnectionId,
		int $blockingConnectionId,
		string $blockingTransactionId
	): void {
		self::assertSame(
			$requestingConnectionId,
			(int) ($wait['requesting_connection'] ?? 0),
			'The observed wait does not belong to the expected requesting connection.'
		);

		$reportedBlockingConnection = $wait['blocking_connection'] ?? null;

		if ($reportedBlockingConnection !== null && (int) $reportedBlockingConnection !== $requestingConnectionId) {
			self::assertSame(
				$blockingConnectionId,
				(int) $reportedBlockingConnection,
				'The observed wait is blocked by a connection that is not the expected holder.'
			);
		}

		self::assertNotSame(
			(string) ($wait['requesting_transaction'] ?? ''),
			(string) ($wait['blocking_transaction'] ?? ''),
			'A lock wait cannot be blocked by its own transaction.'
		);
		self::assertSame(
			$blockingTransactionId,
			(string) ($wait['blocking_transaction'] ?? ''),
			'The observed wait is not blocked by the expected holder transaction.'
		);
		self::assertSame(
			(string) ($wait['blocking_transaction'] ?? ''),
			(string) ($wait['blocking_lock_transaction'] ?? ''),
			'The blocking transaction does not match the transaction of the blocking engine lock.'
		);
	}

	/**
	 * The same wait must still be the one observed before the deadline.
	 *
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 */
	protected function assertSameLockWait(array $before, array $after): void
	{
		foreach ([
			'requesting_connection',
			'requesting_transaction',
			'blocking_transaction',
			'blocking_lock_transaction',
		] as $field) {
			self::assertSame(
				(string) ($before[$field] ?? ''),
				(string) ($after[$field] ?? ''),
				sprintf('The lock wait field <%s> changed while the wait was crossing the deadline.', $field)
			);
		}
	}

	private function writeEvidence(): void
	{
		if ($this->evidenceDirectory === null) {
			return;
		}

		$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->name()) ?? 'evidence';
		$path = $this->evidenceDirectory . '/' . $name . '.json';
		$encoded = json_encode($this->evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

		// Exclusive creation: the evidence file must not already exist, and no
		// concurrent writer may replace it between a check and the write.
		$handle = @fopen($path, 'x');

		if ($handle === false) {
			throw new RuntimeException(sprintf(
				'The evidence file could not be created exclusively (it may already exist): %s.',
				$path
			));
		}

		try {
			$remaining = $encoded;

			while ($remaining !== '') {
				$written = @fwrite($handle, $remaining);

				if ($written === false || $written === 0) {
					throw new RuntimeException(sprintf('The evidence file could not be written: %s.', $path));
				}

				$remaining = substr($remaining, $written);
			}

			if (!fflush($handle)) {
				throw new RuntimeException(sprintf('The evidence file could not be flushed: %s.', $path));
			}
		} finally {
			fclose($handle);
		}
	}

	protected function requireConnection(): Connection
	{
		if ($this->connection === null) {
			$this->connection = DB::connection();
		}

		return $this->connection;
	}
}
