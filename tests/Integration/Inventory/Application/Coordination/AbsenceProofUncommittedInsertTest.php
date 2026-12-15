<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application\Coordination;

use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\PhpUnit\CoordinationWorker;
use Tests\Shared\Infrastructure\PhpUnit\MySqlCoordinationTestCase;
use Throwable;

/**
 * T1 (Block 01 §2.2.1): under READ COMMITTED the blocking absence read must not
 * return absence while another connection holds an uncommitted insert for the
 * same identity.
 */
final class AbsenceProofUncommittedInsertTest extends MySqlCoordinationTestCase
{
	#[Test]
	public function it_should_wait_for_an_uncommitted_insert_and_see_the_row_after_the_commit(): void
	{
		$requestId = UuidMother::create();
		$expiresAt = $this->addSeconds($this->connection, 120);
		$this->assertEffectiveIsolation('READ COMMITTED');

		$this->prepareForFork();
		$worker = $this->forkWorker(function (CoordinationWorker $coordination) use ($requestId, $expiresAt): void {
			$coordination->awaitCommand(['read']);

			$result = $this->runAbsenceRead($coordination->connection(), $requestId, $expiresAt);

			$coordination->write(['event' => 'result', 'result' => $result]);
		});
		$readerId = $this->awaitReady($worker);
		$holderId = $this->reconnectParent();

		$this->connection->statement('SET SESSION innodb_lock_wait_timeout = 30');
		$this->connection->beginTransaction();

		try {
			$insertedAt = $this->dbNow($this->connection);
			$this->trackProbeRequest($requestId);
			$this->connection->table('probe_reservation_requests')->insert([
				'id' => $requestId,
				'expires_at' => $expiresAt,
				'outcome' => null,
				'created_at' => $insertedAt,
			]);

			$this->sendCommand($worker, ['command' => 'read']);
			$lockWait = $this->awaitLockWait($readerId, 'probe_reservation_requests');

			$this->assertNoOutputFor($worker, 5.0);

			$committedAt = $this->dbNow($this->connection);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$result = $this->awaitResult($worker)['result'];

		self::assertIsArray($result);
		self::assertTrue($result['found'], 'The absence read returned NOT_FOUND while the insert was in flight.');
		self::assertFalse($result['stable']);
		self::assertGreaterThanOrEqual(4.5, $result['elapsed_seconds']);
		self::assertSame(30, $result['lock_wait_timeout']);
		self::assertSame('READ COMMITTED', $result['configured_isolation']);

		$row = $this->requestRow($requestId);

		self::assertNotNull($row);
		self::assertNull($row['outcome']);
		self::assertSame($expiresAt, $row['expires_at']);
		self::assertSame(0, $this->outboxCount($requestId));

		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reader_b' => $readerId,
			'blocking_transaction' => $lockWait['blocking_transaction'],
		]);
		$this->record('uncommitted_insert_lock_wait', $lockWait);
		$this->record('t_insert_uncommitted', $insertedAt);
		$this->record('t_commit', $committedAt);
		$this->record('reader_result', $result);
	}

	#[Test]
	public function it_should_see_absence_after_the_insert_is_rolled_back(): void
	{
		$requestId = UuidMother::create();
		$expiresAt = $this->addSeconds($this->connection, 120);

		$this->prepareForFork();
		$worker = $this->forkWorker(function (CoordinationWorker $coordination) use ($requestId, $expiresAt): void {
			$coordination->awaitCommand(['read']);

			$result = $this->runAbsenceRead($coordination->connection(), $requestId, $expiresAt);

			$coordination->write(['event' => 'result', 'result' => $result]);
		});
		$readerId = $this->awaitReady($worker);
		$holderId = $this->reconnectParent();

		$this->connection->statement('SET SESSION innodb_lock_wait_timeout = 30');
		$this->connection->beginTransaction();

		try {
			$insertedAt = $this->dbNow($this->connection);
			$this->trackProbeRequest($requestId);
			$this->connection->table('probe_reservation_requests')->insert([
				'id' => $requestId,
				'expires_at' => $expiresAt,
				'outcome' => null,
				'created_at' => $insertedAt,
			]);

			$this->sendCommand($worker, ['command' => 'read']);
			$lockWait = $this->awaitLockWait($readerId, 'probe_reservation_requests');
			$this->assertNoOutputFor($worker, 5.0);

			$rolledBackAt = $this->dbNow($this->connection);
			$this->connection->rollBack();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$result = $this->awaitResult($worker)['result'];

		self::assertIsArray($result);
		self::assertFalse($result['found'], 'The rolled-back request was still visible.');
		self::assertFalse($result['stable'], 'The deadline had not passed, so the absence is not stable.');
		self::assertNull($this->requestRow($requestId));
		self::assertSame(0, $this->outboxCount($requestId));

		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reader_b' => $readerId,
			'blocking_transaction' => $lockWait['blocking_transaction'],
		]);
		$this->record('uncommitted_insert_lock_wait', $lockWait);
		$this->record('t_insert_uncommitted', $insertedAt);
		$this->record('t_rollback', $rolledBackAt);
		$this->record('reader_result', $result);
	}

	#[Test]
	public function it_should_read_absence_without_waiting_when_no_insert_is_in_flight(): void
	{
		$requestId = UuidMother::create();
		$expiresAt = $this->addSeconds($this->connection, 120);

		$result = $this->runAbsenceRead($this->connection, $requestId, $expiresAt);
		$connectionId = $this->connectionId($this->connection);

		self::assertFalse($result['found']);
		self::assertFalse($result['stable']);
		self::assertLessThan(2.0, $result['elapsed_seconds']);
		self::assertNoLockWait($connectionId, 'probe_reservation_requests');
		self::assertNull($this->requestRow($requestId));

		$this->record('connection_ids', ['reader_b' => $connectionId]);
		$this->record('control_without_insert', $result);
	}
}
