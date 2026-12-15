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

		$expiresAt = $this->addSeconds($this->connection, 3);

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

			$deadlineReachedAt = $this->awaitDbAtLeast($this->connection, $expiresAt);

			$this->sendCommand($reader, ['command' => 'read']);
			$requestWait = $this->awaitLockWait($readerId, 'probe_reservation_requests');

			$releasedAt = $this->dbNow($this->connection);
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
		self::assertTrue($absence['found'], 'The reader returned absence while the request insert was in flight.');

		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);

		self::assertNotNull($request);
		self::assertSame('DEADLINE_PASSED', $request['outcome']);
		self::assertSame([], $this->reservationRows($stockItemId));
		self::assertNotNull($stock);
		self::assertSame(0, (int) $stock['reserved']);
		self::assertSame(0, $this->outboxCount($stockItemId));
		self::assertSame([], $this->requireConnection()->table('probe_checkout_attempts')->get()->all());

		$this->record('scenario', 'B: insert in flight while the stock lock is held');
		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reserver_p' => $reserverId,
			'reader_b' => $readerId,
			'stock_wait_blocking_transaction' => $stockWait['blocking_transaction'],
			'request_wait_blocking_transaction' => $requestWait['blocking_transaction'],
		]);
		$this->record('t_stock_lock_acquired', $lockedAt);
		$this->record('t_request_inserted', $inserted['at']);
		$this->record('t_deadline_reached', $deadlineReachedAt);
		$this->record('t_stock_lock_released', $releasedAt);
		$this->record('stock_lock_wait', $stockWait);
		$this->record('request_insert_lock_wait', $requestWait);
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
