<?php

declare(strict_types=1);

namespace Tests\Integration\Orders\Infrastructure\Console;

use Manager\Orders\Domain\InventoryAvailability\InventoryAvailabilityRepository;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Orders\OrdersIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;

final class ImportInventoryAvailabilitySnapshotCommandTest extends OrdersIntegrationTestCase
{
	private InventoryAvailabilityRepository $repository;
	private string $temporaryDirectory;

	protected function setUp(): void
	{
		parent::setUp();

		$this->repository = $this->service(InventoryAvailabilityRepository::class);
		$this->temporaryDirectory = sys_get_temp_dir() . '/stockflow-snapshot-import-' . bin2hex(random_bytes(6));
		mkdir($this->temporaryDirectory, 0775, true);
	}

	protected function tearDown(): void
	{
		try {
			$this->removeDirectory($this->temporaryDirectory);
		} finally {
			parent::tearDown();
		}
	}

	#[Test]
	public function it_should_import_a_snapshot_file(): void
	{
		$firstProductId = $this->trackNewProduct();
		$firstStockItemId = UuidMother::create();
		$secondProductId = $this->trackNewProduct();
		$secondStockItemId = UuidMother::create();

		$path = $this->writeSnapshotFile('valid.json', [
			'schemaVersion' => 1,
			'generatedAt' => '2026-11-24T12:00:00Z',
			'rows' => [
				[
					'productId' => $firstProductId,
					'stockItemId' => $firstStockItemId,
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T11:59:00Z',
				],
				[
					'productId' => $secondProductId,
					'stockItemId' => $secondStockItemId,
					'onHand' => 8,
					'reserved' => 0,
					'sourceOccurredAt' => '2026-11-24T11:58:00Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $path])
			->expectsOutputToContain('Imported 2 snapshot row(s): 2 applied, 0 stale.')
			->assertSuccessful();

		$first = $this->repository->findByProductId($firstProductId);
		$second = $this->repository->findByProductId($secondProductId);

		self::assertNotNull($first);
		self::assertSame(10, $first->onHand());
		self::assertSame(2, $first->reserved());
		self::assertSame('2026-11-24T12:00:00Z', $first->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));

		self::assertNotNull($second);
		self::assertSame(8, $second->onHand());
		self::assertSame(0, $second->reserved());
		self::assertSame('2026-11-24T12:00:00Z', $second->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_repair_an_equal_second_projection_from_a_snapshot_file(): void
	{
		$productId = $this->trackNewProduct();
		$stockItemId = UuidMother::create();

		$initialPath = $this->writeSnapshotFile('initial-equal-second.json', [
			'schemaVersion' => 1,
			'generatedAt' => '2026-11-24T12:00:00Z',
			'rows' => [
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T11:59:59Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $initialPath])
			->assertSuccessful();

		$repairedPath = $this->writeSnapshotFile('repaired-equal-second.json', [
			'schemaVersion' => 1,
			'generatedAt' => '2026-11-24T12:00:01Z',
			'rows' => [
				[
					'productId' => $productId,
					'stockItemId' => $stockItemId,
					'onHand' => 14,
					'reserved' => 3,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $repairedPath])
			->expectsOutputToContain('Imported 1 snapshot row(s): 1 applied, 0 stale.')
			->assertSuccessful();

		$projection = $this->repository->findByProductId($productId);
		self::assertNotNull($projection);
		self::assertSame(14, $projection->onHand());
		self::assertSame(3, $projection->reserved());
		self::assertSame('2026-11-24T12:00:01Z', $projection->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
	}

	#[Test]
	public function it_should_fail_with_a_clear_message_when_the_file_is_missing(): void
	{
		$missingPath = $this->temporaryDirectory . '/missing.json';

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $missingPath])
			->expectsOutputToContain('does not exist')
			->assertFailed();
	}

	#[Test]
	public function it_should_fail_with_a_clear_message_when_the_snapshot_is_invalid(): void
	{
		$path = $this->temporaryDirectory . '/malformed.json';
		file_put_contents($path, '{not-valid-json');

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $path])
			->expectsOutputToContain('not valid JSON')
			->assertFailed();
	}

	#[Test]
	public function it_should_reject_an_unsupported_schema_version(): void
	{
		$productId = $this->trackNewProduct();
		$path = $this->writeSnapshotFile('unsupported-version.json', [
			'schemaVersion' => 2,
			'generatedAt' => '2026-11-24T12:00:00Z',
			'rows' => [
				[
					'productId' => $productId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 10,
					'reserved' => 2,
					'sourceOccurredAt' => '2026-11-24T11:59:00Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $path])
			->expectsOutputToContain('Unsupported Inventory availability snapshot schema version <2>')
			->assertFailed();

		self::assertNull($this->repository->findByProductId($productId));
	}

	#[Test]
	public function it_should_not_change_the_projection_when_the_file_is_invalid(): void
	{
		$existingProductId = $this->trackNewProduct();
		$existingStockItemId = UuidMother::create();
		$secondProductId = $this->trackNewProduct();

		$initialPath = $this->writeSnapshotFile('initial.json', [
			'schemaVersion' => 1,
			'generatedAt' => '2026-11-24T12:01:00Z',
			'rows' => [
				[
					'productId' => $existingProductId,
					'stockItemId' => $existingStockItemId,
					'onHand' => 20,
					'reserved' => 4,
					'sourceOccurredAt' => '2026-11-24T12:00:00Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $initialPath])
			->assertSuccessful();

		$invalidPath = $this->writeSnapshotFile('invalid-rows.json', [
			'schemaVersion' => 1,
			'generatedAt' => '2026-11-24T12:06:00Z',
			'rows' => [
				[
					'productId' => $existingProductId,
					'stockItemId' => $existingStockItemId,
					'onHand' => 99,
					'reserved' => 0,
					'sourceOccurredAt' => '2026-11-24T12:05:00Z',
				],
				[
					'productId' => $secondProductId,
					'stockItemId' => UuidMother::create(),
					'onHand' => 5,
					'reserved' => 10,
					'sourceOccurredAt' => '2026-11-24T12:05:00Z',
				],
			],
		]);

		$this->artisan('manager:orders:inventory-availability:import', ['--input' => $invalidPath])
			->expectsOutputToContain('reserved quantity <10> cannot be greater than the on-hand quantity <5>')
			->assertFailed();

		$existing = $this->repository->findByProductId($existingProductId);
		self::assertNotNull($existing);
		self::assertSame(20, $existing->onHand());
		self::assertSame(4, $existing->reserved());
		self::assertSame('2026-11-24T12:01:00Z', $existing->sourceOccurredAt()->format('Y-m-d\TH:i:s\Z'));
		self::assertNull($this->repository->findByProductId($secondProductId));
	}

	private function trackNewProduct(): string
	{
		$productId = UuidMother::create();
		$this->trackProduct($productId);

		return $productId;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function writeSnapshotFile(string $filename, array $payload): string
	{
		$path = $this->temporaryDirectory . '/' . $filename;
		file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

		return $path;
	}

	private function removeDirectory(string $directory): void
	{
		if (!is_dir($directory)) {
			return;
		}

		$entries = scandir($directory);

		if ($entries === false) {
			return;
		}

		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}

			$path = $directory . '/' . $entry;

			if (is_dir($path)) {
				$this->removeDirectory($path);
			} else {
				@unlink($path);
			}
		}

		@rmdir($directory);
	}
}
