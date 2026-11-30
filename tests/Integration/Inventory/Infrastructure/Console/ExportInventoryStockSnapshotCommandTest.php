<?php

declare(strict_types=1);

namespace Tests\Integration\Inventory\Infrastructure\Console;

use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Inventory\InventoryIntegrationTestCase;
use Tests\Shared\Domain\UuidMother;

final class ExportInventoryStockSnapshotCommandTest extends InventoryIntegrationTestCase
{
	private string $temporaryDirectory;

	protected function setUp(): void
	{
		parent::setUp();

		$this->temporaryDirectory = sys_get_temp_dir() . '/stockflow-snapshot-export-' . bin2hex(random_bytes(6));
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
	public function it_should_write_a_versioned_snapshot_file(): void
	{
		$firstStockItemId = UuidMother::create();
		$firstProductId = UuidMother::create();
		$secondStockItemId = UuidMother::create();
		$secondProductId = UuidMother::create();

		$this->insertStockItem($firstStockItemId, $firstProductId, 15, 5, '2026-11-24 10:00:00');
		$this->insertStockItem($secondStockItemId, $secondProductId, 20, 0, '2026-11-24 11:00:00');

		$outputPath = $this->temporaryDirectory . '/inventory-snapshot.json';

		$this->artisan('manager:inventory:stock-snapshot:export', ['--output' => $outputPath])
			->expectsOutputToContain('Inventory stock snapshot written to')
			->assertSuccessful();

		self::assertFileExists($outputPath);
		self::assertSame([], glob($this->temporaryDirectory . '/.inventory-stock-snapshot-*') ?: []);

		$contents = file_get_contents($outputPath);
		self::assertIsString($contents);

		$decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($decoded);
		self::assertSame(1, $decoded['schemaVersion']);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $decoded['generatedAt']);
		self::assertCount(2, $decoded['rows']);
		self::assertGreaterThan('2026-11-24T11:00:00Z', $decoded['generatedAt']);

		$rowsByProductId = [];

		foreach ($decoded['rows'] as $row) {
			self::assertArrayNotHasKey('available', $row);
			self::assertArrayNotHasKey('aggregateVersion', $row);
			$rowsByProductId[$row['productId']] = $row;
		}

		self::assertSame([
			'productId' => $firstProductId,
			'stockItemId' => $firstStockItemId,
			'onHand' => 15,
			'reserved' => 5,
			'sourceOccurredAt' => '2026-11-24T10:00:00Z',
		], $rowsByProductId[$firstProductId]);

		self::assertSame([
			'productId' => $secondProductId,
			'stockItemId' => $secondStockItemId,
			'onHand' => 20,
			'reserved' => 0,
			'sourceOccurredAt' => '2026-11-24T11:00:00Z',
		], $rowsByProductId[$secondProductId]);
	}

	#[Test]
	public function it_should_fail_when_the_output_path_is_not_writable(): void
	{
		$missingDirectoryPath = $this->temporaryDirectory . '/missing-directory/snapshot.json';

		$this->artisan('manager:inventory:stock-snapshot:export', ['--output' => $missingDirectoryPath])
			->expectsOutputToContain('is not writable')
			->assertFailed();

		self::assertFileDoesNotExist($missingDirectoryPath);
	}

	#[Test]
	public function it_should_write_utc_timestamps_in_the_expected_format(): void
	{
		$stockItemId = UuidMother::create();
		$productId = UuidMother::create();
		$this->insertStockItem($stockItemId, $productId, 10, 2, '2026-11-24 12:34:56');

		$outputPath = $this->temporaryDirectory . '/utc-snapshot.json';

		$this->withSessionTimeZone('+02:00', function () use ($outputPath): void {
			$this->artisan('manager:inventory:stock-snapshot:export', ['--output' => $outputPath])
				->assertSuccessful();
		});

		$contents = file_get_contents($outputPath);
		self::assertIsString($contents);

		$decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		self::assertIsArray($decoded);
		self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $decoded['generatedAt']);
		self::assertCount(1, $decoded['rows']);
		self::assertSame('2026-11-24T12:34:56Z', $decoded['rows'][0]['sourceOccurredAt']);
	}

	private function insertStockItem(
		string $stockItemId,
		string $productId,
		int $onHand,
		int $reserved,
		string $updatedAt,
	): void {
		$this->trackStockItem($stockItemId);

		$this->connection->table('inventory_stock_items')->insert([
			'id' => $stockItemId,
			'product_id' => $productId,
			'on_hand' => $onHand,
			'reserved' => $reserved,
			'created_at' => $updatedAt,
			'updated_at' => $updatedAt,
		]);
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
