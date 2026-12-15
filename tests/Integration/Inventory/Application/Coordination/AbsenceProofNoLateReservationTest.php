<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application\Coordination;

use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\PhpUnit\CoordinationWorker;
use Tests\Shared\Infrastructure\PhpUnit\MySqlCoordinationTestCase;
use Throwable;

/**
 * T2 (Block 01 §2.2.1): after ABSENT_STABLE for R/E no valid hold for R/E may
 * appear, including the early Cancelled + None path. The reference protocol is
 * test-only and must be repeated against the real Block 01 implementation.
 */
final class AbsenceProofNoLateReservationTest extends MySqlCoordinationTestCase
{
	#[Test]
	public function it_should_reject_a_late_reservation_after_a_stable_absence_was_observed(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$requestId = UuidMother::create();
		$reservationId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);
		$this->trackReservation($reservationId);

		$expiresAt = $this->addSeconds($this->connection, 2);
		$this->assertEffectiveIsolation('READ COMMITTED');

		$reachedAt = $this->awaitDbAtLeast($this->connection, $expiresAt);
		$absence = $this->runAbsenceRead($this->connection, $requestId, $expiresAt);

		self::assertFalse($absence['found']);
		self::assertTrue($absence['stable'], 'ABSENT_STABLE requires t0 >= E, a completed read and an absent row.');

		$result = $this->runReservationProtocol(
			$this->connection,
			$requestId,
			$expiresAt,
			$stockItemId,
			UuidMother::create(),
			$reservationId,
			5
		);

		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);

		self::assertSame('DEADLINE_PASSED', $result['outcome']);
		self::assertNotNull($request);
		self::assertSame('DEADLINE_PASSED', $request['outcome']);
		self::assertSame([], $this->reservationRows($stockItemId));
		self::assertNotNull($stock);
		self::assertSame(0, (int) $stock['reserved']);
		self::assertSame(0, $this->outboxCount($stockItemId));

		$this->record('scenario', 'A: attempt after ABSENT_STABLE');
		$this->record('t_deadline_reached', $reachedAt);
		$this->record('absence_read', $absence);
		$this->record('reservation_protocol', $result);
		$this->record('reservation_rows', []);
		$this->record('stock_reserved', (int) $stock['reserved']);
	}

	#[Test]
	public function it_should_not_return_absence_while_the_reservation_is_waiting_for_the_stock_lock(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$requestId = UuidMother::create();
		$reservationId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);
		$this->trackReservation($reservationId);
		$this->trackProbeRequest($requestId);

		$expiresAt = $this->addSeconds($this->connection, 4);

		$this->prepareForFork();
		$reserver = $this->forkWorker(function (CoordinationWorker $coordination) use (
			$requestId,
			$expiresAt,
			$stockItemId,
			$reservationId
		): void {
			$coordination->awaitCommand(['reserve']);

			$result = $this->runReservationProtocol(
				$coordination->connection(),
				$requestId,
				$expiresAt,
				$stockItemId,
				UuidMother::create(),
				$reservationId,
				5,
				true,
				function () use ($coordination): void {
					$coordination->write([
						'event' => 'request_inserted',
						'at' => $this->dbNow($coordination->connection()),
					]);
				}
			);

			$coordination->write(['event' => 'result', 'result' => $result]);
		});
		$reserverId = $this->awaitReady($reserver);

		$reader = $this->forkWorker(function (CoordinationWorker $coordination) use ($requestId, $expiresAt): void {
			$coordination->awaitCommand(['read']);

			$result = $this->runAbsenceRead($coordination->connection(), $requestId, $expiresAt);

			$coordination->write(['event' => 'result', 'result' => $result]);
		});
		$readerId = $this->awaitReady($reader);
		$holderId = $this->reconnectParent();

		$this->connection->beginTransaction();

		try {
			$lockedAt = $this->dbNow($this->connection);
			$stock = $this->connection->selectOne(
				'SELECT id FROM inventory_stock_items WHERE id = ? FOR UPDATE',
				[$stockItemId]
			);
			self::assertNotNull($stock);

			$this->sendCommand($reserver, ['command' => 'reserve']);
			$inserted = $this->awaitEvent($reserver, 'request_inserted');
			$stockWait = $this->awaitLockWait($reserverId, 'inventory_stock_items');

			// B starts the absence read before E. Its FOR SHARE blocks on P's
			// uncommitted insert, so the wait itself proves the read began in
			// flight and the row's visibility has not been resolved yet.
			$this->sendCommand($reader, ['command' => 'read']);
			$requestWait = $this->awaitLockWait($readerId, 'probe_reservation_requests');

			// The waits must belong to these very sessions: P waits for the
			// transaction A holds, and B waits for P's uncommitted insert.
			// The blocker transaction is read from the holder's own granted
			// lock, so a wait on the same table is not enough to pass.
			$holderTransactionId = $this->grantedTransactionId($holderId, 'inventory_stock_items');
			$reserverTransactionId = (string) $stockWait['requesting_transaction'];

			$this->assertBlockerIdentity($stockWait, $reserverId, $holderId, $holderTransactionId);
			$this->assertBlockerIdentity($requestWait, $readerId, $reserverId, $reserverTransactionId);

			self::assertTrue(
				strcmp($requestWait['first_seen_at'], $expiresAt) < 0,
				'T2-B requires the absence read to be blocked before E.'
			);

			$deadlineReachedAt = $this->awaitDbAtLeast($this->connection, $expiresAt);

			// The lock wait must still be the same in-flight read after E.
			$stockWaitAfterDeadline = $this->lockWait($reserverId, 'inventory_stock_items');
			$requestWaitAfterDeadline = $this->lockWait($readerId, 'probe_reservation_requests');
			self::assertNotNull($stockWaitAfterDeadline, 'P must still be waiting for the stock lock after E.');
			self::assertNotNull($requestWaitAfterDeadline, 'B must still be waiting for the request insert after E.');

			// Same waits, same connections and same transactions: the deadline
			// crossing did not replace or resolve either wait.
			$this->assertSameLockWait($stockWait, $stockWaitAfterDeadline);
			$this->assertSameLockWait($requestWait, $requestWaitAfterDeadline);

			// The holder authorises the release by issuing COMMIT; the instant
			// at which the waiting sessions acquire the lock is not observable
			// from this session, so no release instant is claimed.
			$holderReleaseAuthorizedAt = $this->dbNow($this->connection);
			$commitRequestedAt = $this->dbNow($this->connection);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$reservation = $this->awaitResult($reserver)['result'];
		$absence = $this->awaitResult($reader)['result'];

		self::assertIsArray($reservation);
		self::assertIsArray($absence);
		self::assertTrue(
			strcmp($inserted['at'], $expiresAt) < 0,
			'The reservation request must be inserted before the deadline.'
		);
		self::assertTrue(strcmp($reservation['t_pre'], $expiresAt) < 0);
		self::assertTrue(strcmp($reservation['t_check'], $expiresAt) >= 0);
		self::assertSame('DEADLINE_PASSED', $reservation['outcome']);

		self::assertTrue(strcmp($absence['t0'], $expiresAt) < 0, 'T2-B requires the absence read to start before E.');
		self::assertTrue(
			strcmp($absence['t_completed'], $expiresAt) >= 0,
			'T2-B requires the absence read to finish after E.'
		);
		self::assertTrue($absence['found'], 'The reader must see the committed request row, never an absence.');
		self::assertFalse(
			$absence['stable'],
			'A read that started before E and completed after E cannot accredit ABSENT_STABLE.'
		);

		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);

		self::assertNotNull($request);
		self::assertSame('DEADLINE_PASSED', $request['outcome']);
		self::assertSame([], $this->reservationRows($stockItemId));
		self::assertNotNull($stock);
		self::assertSame(0, (int) $stock['reserved']);
		self::assertSame(0, $this->outboxCount($stockItemId));
		self::assertSame([], $this->requireConnection()->table('probe_checkout_attempts')->get()->all());

		$this->record('scenario', 'B: absence read starts before E and its lock wait crosses E');
		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reserver_p' => $reserverId,
			'reader_b' => $readerId,
			'holder_transaction' => $holderTransactionId,
			'reserver_transaction' => $reserverTransactionId,
			'stock_wait_blocking_transaction' => $stockWait['blocking_transaction'],
			'request_wait_blocking_transaction' => $requestWait['blocking_transaction'],
		]);
		$this->record('temporal_order', [
			't_stock_lock_acquired' => $lockedAt,
			't_request_inserted' => $inserted['at'],
			't_read_started' => $absence['t0'],
			't_request_wait_first_seen' => $requestWait['first_seen_at'],
			't_deadline' => $expiresAt,
			't_deadline_reached' => $deadlineReachedAt,
			'holder_release_authorized_at' => $holderReleaseAuthorizedAt,
			'commit_requested_at' => $commitRequestedAt,
			't_read_completed' => $absence['t_completed'],
		]);
		$this->record('t_stock_lock_acquired', $lockedAt);
		$this->record('t_request_inserted', $inserted['at']);
		$this->record('t_deadline_reached', $deadlineReachedAt);
		$this->record('holder_release_authorized_at', $holderReleaseAuthorizedAt);
		$this->record('commit_requested_at', $commitRequestedAt);
		$this->record('stock_lock_wait', $stockWait);
		$this->record('request_insert_lock_wait', $requestWait);
		$this->record('stock_lock_wait_after_deadline', $stockWaitAfterDeadline);
		$this->record('request_insert_lock_wait_after_deadline', $requestWaitAfterDeadline);
		$this->record('reservation_protocol', $reservation);
		$this->record('absence_read', $absence);
	}

	#[Test]
	public function it_should_reject_a_late_reservation_after_an_early_cancelled_none_terminal(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$requestId = UuidMother::create();
		$reservationId = UuidMother::create();
		$attemptId = UuidMother::create();
		$leaseToken = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);
		$this->trackReservation($reservationId);

		$expiresAt = $this->addSeconds($this->connection, 2);
		$ordersDeadline = $this->addSeconds($this->connection, 60);

		$reachedAt = $this->awaitDbAtLeast($this->connection, $expiresAt);
		$absence = $this->runAbsenceRead($this->connection, $requestId, $expiresAt);
		self::assertTrue($absence['stable']);

		// Documented B41/B50 early terminal: the Orders clock has not reached its
		// own deadline, but Inventory already accredited ABSENT_STABLE.
		$this->insertProbeAttempt($attemptId, 'Cancelled', 'None', $ordersDeadline, $leaseToken, 'cancelled');

		$terminalBefore = $this->attemptRow($attemptId);
		$result = $this->runReservationProtocol(
			$this->connection,
			$requestId,
			$expiresAt,
			$stockItemId,
			UuidMother::create(),
			$reservationId,
			5
		);
		$terminalAfter = $this->attemptRow($attemptId);
		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);

		self::assertSame('DEADLINE_PASSED', $result['outcome']);
		self::assertNotNull($terminalBefore);
		self::assertNotNull($terminalAfter);
		self::assertSame('Cancelled', $terminalAfter['status']);
		self::assertSame('None', $terminalAfter['reservation_state']);
		self::assertSame('cancelled', $terminalAfter['closing_reason']);
		self::assertNull($terminalAfter['reservation_release_reason']);
		self::assertNull($terminalAfter['reservation_resolved_at']);
		self::assertSame($terminalBefore, $terminalAfter);
		self::assertNotNull($request);
		self::assertSame('DEADLINE_PASSED', $request['outcome']);
		self::assertSame([], $this->reservationRows($stockItemId));
		self::assertNotNull($stock);
		self::assertSame(0, (int) $stock['reserved']);
		self::assertSame(0, $this->outboxCount($stockItemId));

		$this->record('scenario', 'C: early Cancelled + None before the Orders deadline');
		$this->record('t_deadline_reached', $reachedAt);
		$this->record('absence_read', $absence);
		$this->record('terminal_before', $terminalBefore);
		$this->record('terminal_after', $terminalAfter);
		$this->record('reservation_protocol', $result);
	}
}
