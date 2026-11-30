<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Console;

use Illuminate\Console\Command;
use Manager\Orders\Application\InventoryAvailability\Import\Exception\InvalidInventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Import\ImportInventoryAvailabilitySnapshot;
use Manager\Orders\Application\InventoryAvailability\Import\InventoryAvailabilitySnapshotParser;

final class ImportInventoryAvailabilitySnapshotCommand extends Command
{
	protected $signature = 'manager:orders:inventory-availability:import
		{--input= : Path to the Inventory availability snapshot JSON file}';

	protected $description = 'Import an Inventory stock snapshot into the Orders availability projection';

	public function __construct(
		private readonly InventoryAvailabilitySnapshotParser $parser,
		private readonly ImportInventoryAvailabilitySnapshot $import,
	) {
		parent::__construct();
	}

	public function handle(): int
	{
		$inputPath = $this->option('input');

		if (!is_string($inputPath) || trim($inputPath) === '') {
			$this->error('The --input option is required.');

			return self::FAILURE;
		}

		if (!is_file($inputPath)) {
			$this->error(sprintf('The snapshot file <%s> does not exist.', $inputPath));

			return self::FAILURE;
		}

		if (!is_readable($inputPath)) {
			$this->error(sprintf('The snapshot file <%s> is not readable.', $inputPath));

			return self::FAILURE;
		}

		$contents = file_get_contents($inputPath);

		if ($contents === false) {
			$this->error(sprintf('The snapshot file <%s> could not be read.', $inputPath));

			return self::FAILURE;
		}

		try {
			$result = ($this->import)($this->parser->parse($contents));
		} catch (InvalidInventoryAvailabilitySnapshot $exception) {
			$this->error($exception->getMessage());

			return self::FAILURE;
		}

		$this->info(sprintf(
			'Imported %d snapshot row(s): %d applied, %d stale.',
			$result->total(),
			$result->applied(),
			$result->stale(),
		));

		return self::SUCCESS;
	}
}
