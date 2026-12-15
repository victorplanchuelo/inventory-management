<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application\Coordination;

use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\PhpUnit\CoordinationWorker;
use Tests\Shared\Infrastructure\PhpUnit\MySqlCoordinationTestCase;
use Throwable;

/**
 * T3 (Block 01 §2.2.1): a real lock wait timeout must not produce absence and
 * must not mutate the attempt. The platform-level UNKNOWN mapping is deferred
 * until the production adapter exists; this test records the raw MySQL codes.
 */
final class AbsenceProofLockTimeoutTest extends MySqlCoordinationTestCase
{
	#[Test]
	public function it_should_surface_a_lock_wait_timeout_without_absence_or_mutations(): void
	{
		$requestId = UuidMother::create();
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$expiresAt = $this->addSeconds($this->connection, 300);

		$this->insertProbeRequest($requestId, $expiresAt);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $expiresAt, $leaseToken);
		$reservationsBefore = $this->requireConnection()->table('inventory_stock_reservations')->count();
		$outboxBefore = $this->requireConnection()->table('outbox')->count();

		$this->prepareForFork();
		$reader = $this->forkWorker(function (CoordinationWorker $coordination) use ($requestId, $expiresAt): void {
			$coordination->awaitCommand(['read']);

			try {
				$absence = $this->runAbsenceRead($coordination->connection(), $requestId, $expiresAt, 1);
				$payload = ['absence' => $absence, 'error' => null];
			} catch (QueryException $error) {
				$payload = ['absence' => null, 'error' => $this->errorInfo($error)];
			}

			$coordination->write(['event' => 'result', 'result' => $payload]);
		});
		$readerId = $this->awaitReady($reader);
		$holderId = $this->reconnectParent();

		$this->connection->beginTransaction();

		try {
			$lockedAt = $this->dbNow($this->connection);
			$row = $this->connection->selectOne(
				'SELECT id FROM probe_reservation_requests WHERE id = ? FOR UPDATE',
				[$requestId]
			);
			self::assertNotNull($row);

			$this->sendCommand($reader, ['command' => 'read']);
			$lockWait = $this->awaitLockWait($readerId, 'probe_reservation_requests');
			$payload = $this->awaitResult($reader)['result'];

			$attemptDuringWait = $this->attemptRow($attemptId);
			$releasedAt = $this->dbNow($this->connection);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		self::assertIsArray($payload);
		self::assertNull($payload['absence'], 'A lock wait timeout must not be returned as absence.');
		self::assertIsArray($payload['error']);
		self::assertSame(1205, $payload['error']['driver_code']);
		self::assertSame('LOCK_WAIT_TIMEOUT', $this->classifiedError($payload['error']));

		$attempt = $this->attemptRow($attemptId);
		$request = $this->requestRow($requestId);

		self::assertNotNull($attemptDuringWait);
		self::assertSame('AwaitingPayment', $attemptDuringWait['status']);
		self::assertSame('Pending', $attemptDuringWait['reservation_state']);
		self::assertNull($attemptDuringWait['closing_reason']);
		self::assertNull($attemptDuringWait['reservation_release_reason']);
		self::assertNull($attemptDuringWait['reservation_resolved_at']);
		self::assertSame($attemptDuringWait, $attempt);
		self::assertNotNull($request);
		self::assertNull($request['outcome']);
		self::assertSame($reservationsBefore, $this->requireConnection()->table('inventory_stock_reservations')->count());
		self::assertSame($outboxBefore, $this->requireConnection()->table('outbox')->count());

		$reRead = $this->runAbsenceRead($this->connection, $requestId, $expiresAt);

		self::assertTrue($reRead['found']);
		self::assertSame('READ COMMITTED', $reRead['configured_isolation']);

		$this->record('scenario', 'T3 lock wait timeout (1205)');
		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reader_b' => $readerId,
			'blocking_transaction' => $lockWait['blocking_transaction'],
		]);
		$this->record('t_locked', $lockedAt);
		$this->record('t_released', $releasedAt);
		$this->record('lock_wait', $lockWait);
		$this->record('raw_error', $payload['error']);
		$this->record('attempt_during_wait', $attemptDuringWait);
		$this->record('retry_after_release', $reRead);
	}

	#[Test]
	public function it_should_surface_a_real_deadlock_with_a_distinct_error_from_a_lock_wait_timeout(): void
	{
		$firstRequestId = UuidMother::create();
		$secondRequestId = UuidMother::create();
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$expiresAt = $this->addSeconds($this->connection, 300);

		$this->insertProbeRequest($firstRequestId, $expiresAt);
		$this->insertProbeRequest($secondRequestId, $expiresAt);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $expiresAt, $leaseToken);
		$reservationsBefore = $this->requireConnection()->table('inventory_stock_reservations')->count();
		$outboxBefore = $this->requireConnection()->table('outbox')->count();

		$this->prepareForFork();
		$worker = $this->forkWorker(function (CoordinationWorker $coordination) use (
			$firstRequestId,
			$secondRequestId
		): void {
			$coordination->awaitCommand(['lock']);
			$connection = $coordination->connection();

			$connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
			$connection->beginTransaction();
			$second = $connection->selectOne(
				'SELECT id FROM probe_reservation_requests WHERE id = ? FOR UPDATE',
				[$secondRequestId]
			);
			self::assertNotNull($second);
			$coordination->write(['event' => 'locked', 'at' => $this->dbNow($connection)]);

			$error = null;

			try {
				$connection->selectOne('SELECT id FROM probe_reservation_requests WHERE id = ? FOR UPDATE', [$firstRequestId]);
			} catch (QueryException $deadlock) {
				$error = $this->errorInfo($deadlock);
			}

			$this->settleTransaction($connection);

			$coordination->write(['event' => 'result', 'result' => ['error' => $error]]);
		});
		$workerId = $this->awaitReady($worker);
		$parentId = $this->reconnectParent();

		$this->connection->beginTransaction();

		try {
			$first = $this->connection->selectOne(
				'SELECT id FROM probe_reservation_requests WHERE id = ? FOR UPDATE',
				[$firstRequestId]
			);
			self::assertNotNull($first);

			$this->sendCommand($worker, ['command' => 'lock']);
			$locked = $this->awaitEvent($worker, 'locked');
			$locksBeforeConflict = $this->grantedRecordLocks('probe_reservation_requests');

			$parentError = null;

			try {
				$this->connection->selectOne(
					'SELECT id FROM probe_reservation_requests WHERE id = ? FOR UPDATE',
					[$secondRequestId]
				);
			} catch (QueryException $deadlock) {
				$parentError = $this->errorInfo($deadlock);
			}

			$releasedAt = $this->dbNow($this->connection);
			$this->settleTransaction($this->connection);

			$workerResult = $this->awaitResult($worker)['result'];
		} catch (Throwable $error) {
			$this->settleTransaction($this->connection);

			throw $error;
		}

		self::assertIsArray($workerResult);
		self::assertGreaterThanOrEqual(2, count($locksBeforeConflict));
		self::assertSame(
			['X,REC_NOT_GAP', 'X,REC_NOT_GAP'],
			array_map(static fn (array $lock): string => (string) $lock['lock_mode'], $locksBeforeConflict)
		);

		$workerError = $workerResult['error'];
		$errors = array_values(
			array_filter([$parentError, $workerError], static fn (mixed $error): bool => is_array($error))
		);

		self::assertNotEmpty($errors, 'The deadlock did not surface a MySQL error on either connection.');

		$driverCodes = array_map(static fn (array $error): ?int => $error['driver_code'], $errors);
		self::assertContains(1213, $driverCodes, 'The real InnoDB deadlock error (1213) was not observed.');

		$attempt = $this->attemptRow($attemptId);
		$firstRow = $this->requestRow($firstRequestId);
		$secondRow = $this->requestRow($secondRequestId);

		self::assertNotNull($attempt);
		self::assertSame('AwaitingPayment', $attempt['status']);
		self::assertSame('Pending', $attempt['reservation_state']);
		self::assertNull($attempt['closing_reason']);
		self::assertNull($attempt['reservation_resolved_at']);
		self::assertNotNull($firstRow);
		self::assertNull($firstRow['outcome']);
		self::assertNotNull($secondRow);
		self::assertNull($secondRow['outcome']);
		self::assertSame($reservationsBefore, $this->requireConnection()->table('inventory_stock_reservations')->count());
		self::assertSame($outboxBefore, $this->requireConnection()->table('outbox')->count());

		$this->record('scenario', 'T3 real deadlock (1213)');
		$this->record('connection_ids', [
			'holder_a' => $parentId,
			'worker_b' => $workerId,
			'blocking_wait_started_at' => $locked['at'] ?? null,
		]);
		$this->record('t_released', $releasedAt);
		$this->record('granted_record_locks_before_conflict', $locksBeforeConflict);
		$this->record('parent_error', $parentError);
		$this->record('worker_error', $workerError);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function errorInfo(QueryException $error): array
	{
		$info = $error->errorInfo;

		return [
			'class' => $error::class,
			'sqlstate' => is_array($info) ? ($info[0] ?? null) : null,
			'driver_code' => is_array($info) && isset($info[1]) ? (int) $info[1] : null,
			'message' => $error->getMessage(),
		];
	}

	/**
	 * @param array<string, mixed> $error
	 */
	private function classifiedError(array $error): string
	{
		return match ($error['driver_code']) {
			1205 => 'LOCK_WAIT_TIMEOUT',
			1213 => 'DEADLOCK',
			default => 'UNCLASSIFIED',
		};
	}
}
