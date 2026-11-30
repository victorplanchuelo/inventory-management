<?php

declare(strict_types=1);

namespace Manager\Inventory\Infrastructure\Console;

use Illuminate\Console\Command;
use JsonException;
use Manager\Inventory\Application\Snapshot\ExportInventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshot;
use Manager\Inventory\Application\Snapshot\InventoryStockSnapshotRow;
use RuntimeException;
use Throwable;

final class ExportInventoryStockSnapshotCommand extends Command
{
	private const DATE_FORMAT = 'Y-m-d\TH:i:s\Z';
	private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

	protected $signature = 'manager:inventory:stock-snapshot:export
		{--output= : Destination path for the snapshot JSON file}';

	protected $description = 'Export the current Inventory stock state as a versioned JSON snapshot';

	public function __construct(private readonly ExportInventoryStockSnapshot $export)
	{
		parent::__construct();
	}

	public function handle(): int
	{
		$outputPath = $this->option('output');

		if (!is_string($outputPath) || trim($outputPath) === '') {
			$this->error('The --output option is required.');

			return self::FAILURE;
		}

		$directory = dirname($outputPath);

		if (!is_dir($directory) || !is_writable($directory)) {
			$this->error(sprintf('The snapshot output directory <%s> is not writable.', $directory));

			return self::FAILURE;
		}

		if (is_file($outputPath) && !is_writable($outputPath)) {
			$this->error(sprintf('The snapshot output path <%s> is not writable.', $outputPath));

			return self::FAILURE;
		}

		try {
			$json = $this->encode(($this->export)());
			$this->writeAtomically($outputPath, $json);
		} catch (Throwable $exception) {
			$this->error(sprintf('The snapshot could not be written: %s', $exception->getMessage()));

			return self::FAILURE;
		}

		$this->info(sprintf('Inventory stock snapshot written to <%s>.', $outputPath));

		return self::SUCCESS;
	}

	/**
	 * @throws JsonException
	 */
	private function encode(InventoryStockSnapshot $snapshot): string
	{
		$rows = [];

		foreach ($snapshot->rows() as $row) {
			$rows[] = $this->rowToArray($row);
		}

		return json_encode([
			'schemaVersion' => $snapshot->schemaVersion(),
			'generatedAt' => $snapshot->generatedAt()->format(self::DATE_FORMAT),
			'rows' => $rows,
		], self::JSON_FLAGS) . "\n";
	}

	/**
	 * @return array{productId: string, stockItemId: string, onHand: int, reserved: int, sourceOccurredAt: string}
	 */
	private function rowToArray(InventoryStockSnapshotRow $row): array
	{
		return [
			'productId' => $row->productId(),
			'stockItemId' => $row->stockItemId(),
			'onHand' => $row->onHand(),
			'reserved' => $row->reserved(),
			'sourceOccurredAt' => $row->sourceOccurredAt()->format(self::DATE_FORMAT),
		];
	}

	private function writeAtomically(string $outputPath, string $contents): void
	{
		$temporaryPath = tempnam(dirname($outputPath), '.inventory-stock-snapshot-');

		if ($temporaryPath === false) {
			throw new RuntimeException(sprintf('A temporary file could not be created for <%s>.', $outputPath));
		}

		try {
			$expectedBytes = strlen($contents);
			$writtenBytes = file_put_contents($temporaryPath, $contents);

			if ($writtenBytes === false) {
				throw new RuntimeException(sprintf('The temporary snapshot file <%s> could not be written.', $temporaryPath));
			}

			if ($writtenBytes !== $expectedBytes) {
				throw new RuntimeException(sprintf(
					'The temporary snapshot file <%s> was written partially (%d of %d bytes).',
					$temporaryPath,
					$writtenBytes,
					$expectedBytes
				));
			}

			if (!rename($temporaryPath, $outputPath)) {
				throw new RuntimeException(sprintf('The snapshot file could not be moved to <%s>.', $outputPath));
			}
		} finally {
			if (is_file($temporaryPath)) {
				@unlink($temporaryPath);
			}
		}
	}
}
