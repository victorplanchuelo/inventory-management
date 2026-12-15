<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Application\Coordination;

use PHPUnit\Framework\Attributes\Test;
use Tests\Shared\Domain\UuidMother;
use Tests\Shared\Infrastructure\PhpUnit\CoordinationWorker;
use Tests\Shared\Infrastructure\PhpUnit\MySqlCoordinationTestCase;
use Throwable;

/**
 * T4a (Block 01 §2.2.1): P arrives before E, waits for the stock lock and
 * acquires it after E. The deadline check is a statement executed after the
 * lock, so the result must be DEADLINE_PASSED and no reservation may exist.
 */
final class DeadlineCheckLockWaitCrossesDeadlineTest extends MySqlCoordinationTestCase
{
	#[Test]
	public function it_should_reject_a_reservation_whose_deadline_check_happens_after_the_stock_lock_wait(): void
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
			$releasedAt = $this->dbNow($this->connection);
			$this->connection->commit();
		} catch (Throwable $error) {
			if ($this->connection->transactionLevel() > 0) {
				$this->connection->rollBack();
			}

			throw $error;
		}

		$result = $this->awaitResult($reserver)['result'];
		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);

		self::assertIsArray($result);
		self::assertTrue(strcmp($inserted['at'], $expiresAt) < 0, 'T4a requires P to arrive before E.');
		self::assertSame('DEADLINE_PASSED', $result['outcome']);
		self::assertTrue(
			strcmp($result['t_check'], $expiresAt) >= 0,
			'The post-lock clock check must be at or after the deadline.'
		);
		self::assertSame('REPEATABLE READ', $result['configured_isolation']);
		self::assertNotNull($request);
		self::assertSame('DEADLINE_PASSED', $request['outcome']);
		self::assertSame([], $this->reservationRows($stockItemId));
		self::assertNotNull($stock);
		self::assertSame(0, (int) $stock['reserved']);
		self::assertSame(0, $this->outboxCount($stockItemId));

		$this->record('scenario', 'T4a: stock lock wait crosses E');
		$this->record('connection_ids', [
			'holder_a' => $holderId,
			'reserver_p' => $reserverId,
			'blocking_transaction' => $stockWait['blocking_transaction'],
		]);
		$this->record('t_stock_lock_acquired', $lockedAt);
		$this->record('t_request_inserted', $inserted['at']);
		$this->record('t_deadline_reached', $deadlineReachedAt);
		$this->record('t_stock_lock_released', $releasedAt);
		$this->record('stock_lock_wait', $stockWait);
		$this->record('reservation_protocol', $result);
	}

	#[Test]
	public function it_should_reserve_when_the_deadline_check_completes_before_the_deadline(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$requestId = UuidMother::create();
		$reservationId = UuidMother::create();
		$orderId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10);
		$this->trackReservation($reservationId);

		$expiresAt = $this->addSeconds($this->connection, 60);

		$result = $this->runReservationProtocol(
			$this->connection,
			$requestId,
			$expiresAt,
			$stockItemId,
			$orderId,
			$reservationId,
			5
		);

		$request = $this->requestRow($requestId);
		$stock = $this->stockRow($stockItemId);
		$reservations = $this->reservationRows($stockItemId);

		self::assertSame('RESERVED', $result['outcome']);
		self::assertTrue(strcmp($result['t_check'], $expiresAt) < 0);
		self::assertNotNull($request);
		self::assertNull($request['outcome']);
		self::assertNotNull($stock);
		self::assertSame(5, (int) $stock['reserved']);
		self::assertCount(1, $reservations);
		self::assertSame($reservationId, $reservations[0]['id']);
		self::assertSame('active', $reservations[0]['status']);
		self::assertSame(5, (int) $reservations[0]['quantity']);

		$this->record('scenario', 'T4a control: deadline check completes before E');
		$this->record('reservation_protocol', $result);
		$this->record('reservation_rows', $reservations);
		$this->record('stock_reserved', (int) $stock['reserved']);
	}
}
