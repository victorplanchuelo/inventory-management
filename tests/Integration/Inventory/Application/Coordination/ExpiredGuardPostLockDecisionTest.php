<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application\Coordination;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\PhpUnit\CoordinationWorker;
use Tests\Shared\Infrastructure\PhpUnit\MySqlCoordinationTestCase;
use Throwable;

/**
 * T4b (Block 01 §2.2.1, B42/B49): the transition to Expired acquires the
 * attempt row lock, reads `decision_time` in an independent statement after
 * the lock and applies `reservation_deadline <= :decision_time` inside the
 * UPDATE that writes the terminal. Both origins and the negative tuple/lease
 * controls are covered by this probe. It is test-only: it proves the design's
 * locking and clock ordering, not a production adapter.
 */
final class ExpiredGuardPostLockDecisionTest extends MySqlCoordinationTestCase
{
	#[Test]
	public function it_should_expire_an_awaiting_payment_pending_attempt_after_the_lock_wait_crosses_the_deadline(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration($attemptId, $expected, 'None', null, $deadline, true, null);
		$protocol = $observed['protocol'];

		self::assertTrue(
			strcmp($observed['lock_wait']['first_seen_at'], $deadline) < 0,
			'T4b requires the expiration transaction to wait before the deadline.'
		);
		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(1, $protocol['rows_affected']);
		self::assertSame([], $this->guardDiff($expected, $protocol['locked_row_before']));
		self::assertStringContainsString('reservation_deadline <= ?', (string) $protocol['guard_sql']);
		self::assertStringNotContainsString('UTC_TIMESTAMP', (string) $protocol['guard_sql']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('Expired', $final['status']);
		self::assertSame('None', $final['reservation_state']);
		self::assertSame('deadline', $final['closing_reason']);
		self::assertNull($final['reservation_release_reason']);
		self::assertSame($protocol['decision_time'], $final['reservation_resolved_at']);
		self::assertSame($protocol['decision_time'], $final['updated_at']);

		$this->record('scenario', 'T4b-1: AwaitingPayment + Pending, lock wait crosses E');
		$this->record('expected_guards', $expected);
		$this->record('deadline_reached_at', $observed['deadline_reached_at']);
		$this->record('holder_release_authorized_at', $observed['holder_release_authorized_at']);
		$this->record('lock_wait', $observed['lock_wait']);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_expire_a_releasing_release_pending_attempt_after_the_lock_wait_crosses_the_deadline(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'Releasing', 'ReleasePending', $deadline, $leaseToken, 'deadline');
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration($attemptId, $expected, 'Released', 'expired', $deadline, true, null);
		$protocol = $observed['protocol'];

		self::assertTrue(strcmp($observed['lock_wait']['first_seen_at'], $deadline) < 0);
		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(1, $protocol['rows_affected']);
		self::assertSame([], $this->guardDiff($expected, $protocol['locked_row_before']));
		self::assertStringContainsString('reservation_deadline <= ?', (string) $protocol['guard_sql']);
		self::assertStringNotContainsString('UTC_TIMESTAMP', (string) $protocol['guard_sql']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('Expired', $final['status']);
		self::assertSame('Released', $final['reservation_state']);
		self::assertSame('deadline', $final['closing_reason']);
		self::assertSame('expired', $final['reservation_release_reason']);
		self::assertSame($protocol['decision_time'], $final['reservation_resolved_at']);
		self::assertSame($protocol['decision_time'], $final['updated_at']);

		$this->record('scenario', 'T4b-2: Releasing + ReleasePending, lock wait crosses E');
		$this->record('expected_guards', $expected);
		$this->record('deadline_reached_at', $observed['deadline_reached_at']);
		$this->record('holder_release_authorized_at', $observed['holder_release_authorized_at']);
		$this->record('lock_wait', $observed['lock_wait']);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_apply_no_terminal_when_the_status_changed_before_the_lock_was_acquired(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		// N1 is an artificial SQL predicate control: the holder mutates `status`
		// directly to prove the tuple guard. It is not a valid state-machine
		// transition and it is not a cancellation test.
		$observed = $this->coordinateExpiration(
			$attemptId,
			$expected,
			'None',
			null,
			$deadline,
			true,
			static function (Connection $connection, string $id): void {
				self::assertSame(1, $connection->update(
					"UPDATE probe_checkout_attempts SET status = 'Releasing' WHERE id = ?",
					[$id]
				));
			}
		);
		$protocol = $observed['protocol'];

		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(0, $protocol['rows_affected']);
		$diff = $this->guardDiff($expected, $protocol['locked_row_before']);
		self::assertNotEmpty($diff);
		self::assertSame('status', $diff[0]['field']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('Releasing', $final['status']);
		self::assertSame('Pending', $final['reservation_state']);
		self::assertNull($final['closing_reason']);
		self::assertSame($leaseToken, $final['lease_token']);
		self::assertNull($final['reservation_resolved_at']);
		self::assertSame($expected['updated_at'], $final['updated_at']);

		$this->record('scenario', 'T4b-N1: artificial SQL predicate control, status changed');
		$this->record('artificial_predicate_control', true);
		$this->record('valid_state_transition', false);
		$this->record('cancellation_test', false);
		$this->record('expected_guards', $expected);
		$this->record('guard_diff', $diff);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_apply_no_terminal_when_the_lease_was_rotated_before_the_lock_was_acquired(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$rotatedToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration(
			$attemptId,
			$expected,
			'None',
			null,
			$deadline,
			true,
			static function (Connection $connection, string $id) use ($rotatedToken): void {
				self::assertSame(1, $connection->update(
					'UPDATE probe_checkout_attempts SET lease_token = ? WHERE id = ?',
					[$rotatedToken, $id]
				));
			}
		);
		$protocol = $observed['protocol'];

		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(0, $protocol['rows_affected']);
		$diff = $this->guardDiff($expected, $protocol['locked_row_before']);
		self::assertNotEmpty($diff);
		self::assertSame('lease_token', $diff[0]['field']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('AwaitingPayment', $final['status']);
		self::assertSame('Pending', $final['reservation_state']);
		self::assertNull($final['closing_reason']);
		self::assertSame($rotatedToken, $final['lease_token']);
		self::assertNull($final['reservation_resolved_at']);
		self::assertSame($expected['updated_at'], $final['updated_at']);

		$this->record('scenario', 'T4b-N2: lease rotated before the lock was acquired');
		$this->record('expected_guards', $expected);
		$this->record('guard_diff', $diff);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_apply_no_terminal_when_the_reservation_state_changed_before_the_lock_was_acquired(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration(
			$attemptId,
			$expected,
			'None',
			null,
			$deadline,
			true,
			static function (Connection $connection, string $id): void {
				self::assertSame(1, $connection->update(
					'UPDATE probe_checkout_attempts SET reservation_state = ? WHERE id = ?',
					['ReleasePending', $id]
				));
			}
		);
		$protocol = $observed['protocol'];

		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(0, $protocol['rows_affected']);
		$diff = $this->guardDiff($expected, $protocol['locked_row_before']);
		self::assertNotEmpty($diff);
		self::assertSame('reservation_state', $diff[0]['field']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('AwaitingPayment', $final['status']);
		self::assertSame('ReleasePending', $final['reservation_state']);
		self::assertNull($final['closing_reason']);
		self::assertSame($leaseToken, $final['lease_token']);
		self::assertNull($final['reservation_resolved_at']);
		self::assertSame($expected['updated_at'], $final['updated_at']);

		$this->record('scenario', 'T4b-N3: reservation_state changed before the lock was acquired');
		$this->record('expected_guards', $expected);
		$this->record('guard_diff', $diff);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_apply_no_terminal_when_the_closing_reason_changed_before_the_lock_was_acquired(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 3);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration(
			$attemptId,
			$expected,
			'None',
			null,
			$deadline,
			true,
			static function (Connection $connection, string $id): void {
				self::assertSame(1, $connection->update(
					"UPDATE probe_checkout_attempts SET closing_reason = 'cancelled' WHERE id = ?",
					[$id]
				));
			}
		);
		$protocol = $observed['protocol'];

		$this->assertTemporalChain($deadline, $observed, $protocol);
		self::assertSame(0, $protocol['rows_affected']);
		$diff = $this->guardDiff($expected, $protocol['locked_row_before']);
		self::assertNotEmpty($diff);
		self::assertSame('closing_reason', $diff[0]['field']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('AwaitingPayment', $final['status']);
		self::assertSame('Pending', $final['reservation_state']);
		self::assertSame('cancelled', $final['closing_reason']);
		self::assertSame($leaseToken, $final['lease_token']);
		self::assertNull($final['reservation_resolved_at']);
		self::assertSame($expected['updated_at'], $final['updated_at']);

		$this->record('scenario', 'T4b-N4: closing_reason changed before the lock was acquired');
		$this->record('expected_guards', $expected);
		$this->record('guard_diff', $diff);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	#[Test]
	public function it_should_apply_no_terminal_when_the_decision_time_is_before_the_deadline(): void
	{
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$deadline = $this->addSeconds($this->connection, 60);
		$this->insertProbeAttempt($attemptId, 'AwaitingPayment', 'Pending', $deadline, $leaseToken);
		$expected = $this->captureGuards($attemptId);

		$observed = $this->coordinateExpiration($attemptId, $expected, 'None', null, $deadline, false, null);
		$protocol = $observed['protocol'];

		self::assertSame(0, $protocol['rows_affected']);
		self::assertTrue(
			strcmp((string) $protocol['decision_time'], $deadline) < 0,
			'N5 requires decision_time to be earlier than the deadline.'
		);
		self::assertTrue(
			strcmp((string) $observed['holder_release_authorized_at'], $deadline) < 0,
			'N5 requires the holder to authorise the release before the deadline.'
		);
		self::assertSame([], $this->guardDiff($expected, $protocol['locked_row_before']));
		self::assertStringContainsString('reservation_deadline <= ?', (string) $protocol['guard_sql']);

		$final = $this->attemptRow($attemptId);
		self::assertNotNull($final);
		self::assertSame('AwaitingPayment', $final['status']);
		self::assertSame('Pending', $final['reservation_state']);
		self::assertNull($final['closing_reason']);
		self::assertNull($final['reservation_release_reason']);
		self::assertSame($leaseToken, $final['lease_token']);
		self::assertNull($final['reservation_resolved_at']);
		self::assertSame($expected['updated_at'], $final['updated_at']);

		$this->record('scenario', 'T4b-N5: decision_time before the deadline, no terminal');
		$this->record('expected_guards', $expected);
		$this->record('holder_release_authorized_at', $observed['holder_release_authorized_at']);
		$this->record('protocol', $protocol);
		$this->record('final_row', $final);
	}

	/**
	 * Holds the attempt row from the parent session, lets B wait on its
	 * `SELECT ... FOR UPDATE`, optionally mutates the tuple while it is locked,
	 * and releases it only after `E` (or immediately for N5).
	 *
	 * @param array{status: string, reservation_state: string, closing_reason: string|null, lease_token: string, reservation_deadline: string, updated_at: string} $expected
	 * @param (callable(Connection, string): void)|null $mutateWhileHoldingLock
	 * @return array<string, mixed>
	 */
	private function coordinateExpiration(
		string $attemptId,
		array $expected,
		string $targetState,
		?string $targetReleaseReason,
		string $deadline,
		bool $waitForDeadline,
		?callable $mutateWhileHoldingLock
	): array {
		$this->prepareForFork();
		$worker = $this->forkWorker(function (CoordinationWorker $coordination) use (
			$attemptId,
			$expected,
			$targetState,
			$targetReleaseReason
		): void {
			$coordination->awaitCommand(['expire']);

			$result = $this->runExpiredGuardProtocol(
				$coordination->connection(),
				$attemptId,
				$expected,
				$targetState,
				$targetReleaseReason
			);

			$coordination->write(['event' => 'result', 'result' => $result]);
		});
		$workerId = $this->awaitReady($worker);
		$holderId = $this->reconnectParent();

		$this->connection->beginTransaction();

		try {
			$lockedAt = $this->dbNow($this->connection);
			$row = $this->connection->selectOne(
				'SELECT id FROM probe_checkout_attempts WHERE id = ? FOR UPDATE',
				[$attemptId]
			);
			self::assertNotNull($row);

			$this->sendCommand($worker, ['command' => 'expire']);
			$lockWait = $this->awaitLockWait($workerId, 'probe_checkout_attempts');

			// The wait must be the one created by this scenario: the worker is
			// the requester and the holder session, identified by its own
			// granted record lock, owns the blocking transaction.
			$holderTransactionId = $this->grantedTransactionId($holderId, 'probe_checkout_attempts');
			$this->assertBlockerIdentity($lockWait, $workerId, $holderId, $holderTransactionId);

			if ($mutateWhileHoldingLock !== null) {
				$mutateWhileHoldingLock($this->connection, $attemptId);
			}

			$deadlineReachedAt = $waitForDeadline
				? $this->awaitDbAtLeast($this->connection, $deadline)
				: null;

			// Read from MySQL immediately before COMMIT: this is the holder's
			// authorisation to release, not the instant the lock was released.
			$holderReleaseAuthorizedAt = $this->dbNow($this->connection);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$result = $this->awaitResult($worker)['result'];
		self::assertIsArray($result, 'The expiration worker did not return the protocol evidence.');

		/** @var array<string, mixed> $protocol */
		$protocol = $result;

		return [
			'holder_connection_id' => $holderId,
			'holder_transaction_id' => $holderTransactionId,
			'worker_connection_id' => $workerId,
			'locked_at' => $lockedAt,
			'lock_wait' => $lockWait,
			'deadline_reached_at' => $deadlineReachedAt,
			'holder_release_authorized_at' => $holderReleaseAuthorizedAt,
			'protocol' => $protocol,
		];
	}

	/**
	 * @return array{status: string, reservation_state: string, closing_reason: string|null, lease_token: string, reservation_deadline: string, updated_at: string}
	 */
	private function captureGuards(string $attemptId): array
	{
		$row = $this->attemptRow($attemptId);
		self::assertNotNull($row);

		return [
			'status' => (string) $row['status'],
			'reservation_state' => (string) $row['reservation_state'],
			'closing_reason' => $row['closing_reason'] === null ? null : (string) $row['closing_reason'],
			'lease_token' => (string) $row['lease_token'],
			'reservation_deadline' => (string) $row['reservation_deadline'],
			'updated_at' => (string) $row['updated_at'],
		];
	}

	/**
	 * @param array{status: string, reservation_state: string, closing_reason: string|null, lease_token: string, reservation_deadline: string, updated_at: string} $expected
	 * @param array<string, mixed>|null $lockedRow
	 * @return list<array{field: string, expected: string|null, observed: string|null}>
	 */
	private function guardDiff(array $expected, ?array $lockedRow): array
	{
		$guards = [
			'status' => $expected['status'],
			'reservation_state' => $expected['reservation_state'],
			'closing_reason' => $expected['closing_reason'],
			'lease_token' => $expected['lease_token'],
			'reservation_deadline' => $expected['reservation_deadline'],
		];
		$diff = [];

		foreach ($guards as $field => $value) {
			$observed = $lockedRow[$field] ?? null;
			$observed = $observed === null ? null : (string) $observed;

			if ($observed !== $value) {
				$diff[] = ['field' => $field, 'expected' => $value, 'observed' => $observed];
			}
		}

		return $diff;
	}

	/**
	 * E <= holder_release_authorized_at <= post_lock_observed_at <= decision_time.
	 *
	 * @param array<string, mixed> $observed
	 * @param array<string, mixed> $protocol
	 */
	private function assertTemporalChain(string $deadline, array $observed, array $protocol): void
	{
		$release = (string) $observed['holder_release_authorized_at'];
		$postLock = (string) $protocol['post_lock_observed_at'];
		$decision = (string) $protocol['decision_time'];

		self::assertTrue(strcmp($release, $deadline) >= 0, 'The holder must authorise the release at or after E.');
		self::assertTrue(
			strcmp($postLock, $release) >= 0,
			'The lock cannot be observed before the holder authorised its release.'
		);
		self::assertTrue(
			strcmp($decision, $postLock) >= 0,
			'decision_time must be read after the lock was acquired, never before the wait.'
		);
		self::assertTrue(strcmp($decision, $deadline) >= 0, 'decision_time must be at or after E on this path.');
	}
}
