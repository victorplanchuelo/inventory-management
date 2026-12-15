<?php

declare(strict_types=1);

namespace Tests\Shared\Infrastructure\PhpUnit;

use Illuminate\Database\Connection;
use RuntimeException;

final class CoordinationWorker
{
	/**
	 * @param resource $socket
	 */
	public function __construct(
		private readonly Connection $connection,
		private readonly mixed $socket,
		private readonly int $connectionId
	) {}

	public function connection(): Connection
	{
		return $this->connection;
	}

	public function connectionId(): int
	{
		return $this->connectionId;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function read(): array
	{
		$line = fgets($this->socket);

		if (!is_string($line) || trim($line) === '') {
			throw new RuntimeException('The coordination worker received no command.');
		}

		$message = json_decode(trim($line), true, 512, JSON_THROW_ON_ERROR);

		if (!is_array($message)) {
			throw new RuntimeException('The coordination worker received an invalid command.');
		}

		/** @var array<string, mixed> $message */
		return $message;
	}

	/**
	 * @param array<string, mixed> $message
	 */
	public function write(array $message): void
	{
		$encoded = json_encode($message, JSON_THROW_ON_ERROR) . "\n";

		if (fwrite($this->socket, $encoded) === false) {
			throw new RuntimeException('The coordination worker could not write a message.');
		}

		fflush($this->socket);
	}

	/**
	 * @param list<string> $commands
	 * @return array<string, mixed>
	 */
	public function awaitCommand(array $commands): array
	{
		$message = $this->read();
		$command = $message['command'] ?? null;

		if (!is_string($command) || !in_array($command, $commands, true)) {
			throw new RuntimeException(sprintf(
				'The coordination worker received an unexpected command <%s>.',
				is_string($command) ? $command : 'null'
			));
		}

		return $message;
	}
}
