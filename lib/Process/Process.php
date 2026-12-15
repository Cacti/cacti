<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Process;

use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Stringable;
use Throwable;

final class CactiProcessTimeout extends RuntimeException {
}

/**
 * Run an argument vector directly, without a shell, and report how it ended.
 *
 * The relay given to launch() receives (stream, bytes) as output arrives; the
 * stream is FROM_STDOUT or FROM_STDERR. Input, both outputs and the time limit
 * are served by awaitExit(), so call it soon after launch().
 */
final class Process {
	public const FROM_STDOUT = 'out', FROM_STDERR = 'err';

	private mixed $child = null;
	/** @var array<int,resource> */
	private array $pipes       = [];
	private ?int $exit         = null;
	private ?float $started    = null;
	private bool $capture      = true;
	private bool $terminal     = false;
	private bool $pumping      = false;
	private array $buffers     = [self::FROM_STDOUT => '', self::FROM_STDERR => ''];
	private ?Closure $relay    = null;
	private ?Generator $chunks = null;
	private string $pending    = '';
	private bool $advance      = false;

	/**
	 * @param non-empty-list<string>          $command
	 * @param array<string,string|false>|null $env                added to the environment; false leaves a name out
	 * @param ?float                          $timeout            seconds the child may run; null or 0 for no limit
	 * @param bool                            $inheritEnvironment false to start from an empty environment
	 */
	public function __construct(private readonly array $command, private readonly ?string $cwd = null, private readonly ?array $env = null, private readonly mixed $input = null, private readonly ?float $timeout = 60.0, private readonly bool $inheritEnvironment = true) {
		if ($timeout !== null && ($timeout < 0 || !is_finite($timeout))) {
			throw new InvalidArgumentException('Invalid timeout');
		}

		if ($input !== null && !is_scalar($input) && !is_resource($input) && !is_iterable($input) && !$input instanceof Stringable) {
			throw new InvalidArgumentException('Invalid input');
		}
	}

	/** One object stands for one child, so a copy would share its pipes. */
	private function __clone() {
	}

	public function __destruct() {
		if (is_resource($this->child)) {
			$this->abort();
		}
	}

	/** Start the child. An object runs one child in its life. */
	public function launch(?callable $relay = null): void {
		if ($this->started !== null) {
			throw new LogicException('Process already started');
		}

		$this->relay = $relay === null ? null : Closure::fromCallable($relay);
		$descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];

		if ($this->terminal) {
			$descriptors = [STDIN, STDOUT, STDERR];
		} elseif (is_resource($this->input) && !in_array(stream_get_meta_data($this->input)['stream_type'], ['MEMORY', 'TEMP'], true)) {
			// Give real descriptors to the child. Reading a live pipe here would
			// block timeout checks. Only in-memory streams need a parent-side pump.
			$descriptors[0] = $this->input;
		}
		$environment = $this->inheritEnvironment ? null : [];

		if ($this->env !== null) {
			$environment = array_filter($this->env + ($this->inheritEnvironment ? getenv() : []), static fn ($value) => $value !== false);
		}
		$pipes       = [];
		$this->child = @proc_open($this->command, $descriptors, $pipes, $this->cwd, $environment);

		if (!is_resource($this->child)) {
			throw new RuntimeException('Unable to start process');
		}
		$this->started = microtime(true);
		$this->pipes   = $pipes;

		foreach ($pipes as $pipe) {
			stream_set_blocking($pipe, false);
		}

		if (isset($pipes[0])) {
			$this->chunks = self::inputChunks($this->input);

			if ($this->input === null) {
				$this->closePipe(0);
			}
		}
	}

	private static function inputChunks(mixed $input): Generator {
		if (is_resource($input)) {
			while (!feof($input)) {
				$data = fread($input, 8192);

				if ($data === false) {
					throw new RuntimeException('Input read failed');
				}

				yield $data;
			}
		} elseif (is_iterable($input)) {
			foreach ($input as $chunk) {
				yield (string)$chunk;
			}
		} else {
			yield (string)$input;
		}
	}

	private function closePipe(int $i): void {
		if (isset($this->pipes[$i])) {
			fclose($this->pipes[$i]);
			unset($this->pipes[$i]);
		}
	}

	private function writeInput(): void {
		if ($this->pending === '' && $this->chunks !== null) {
			if ($this->advance) {
				$this->chunks->next();
			}

			if (!$this->chunks->valid()) {
				$this->closePipe(0);

				return;
			}
			$this->pending = $this->chunks->current();
			$this->advance = true;
		}

		if ($this->pending === '') {
			return;
		}
		$bytes = @fwrite($this->pipes[0], $this->pending, 8192);

		if ($bytes === false) {
			$this->closePipe(0);
		} else {
			$this->pending = substr($this->pending, $bytes);
		}
	}

	private function readPipe(int $index): bool {
		$pipe = $this->pipes[$index];
		$data = @fread($pipe, 8192);

		if ($data === false || feof($pipe)) {
			$this->closePipe($index);
		}

		if ($data === false || $data === '') {
			return false;
		}
		$type = $index === 1 ? self::FROM_STDOUT : self::FROM_STDERR;

		if ($this->capture) {
			$this->buffers[$type] .= $data;
		}

		if ($this->relay !== null) {
			($this->relay)($type, $data);
		}

		return true;
	}

	// Feed stdin and drain both outputs together so a full pipe cannot deadlock the child.
	private function pump(): void {
		$this->pumping = true;

		try {
			$this->enforceLimit();
			$read   = array_values(array_intersect_key($this->pipes, [1 => true, 2 => true]));
			$write  = isset($this->pipes[0]) ? [$this->pipes[0]] : [];
			$except = null;

			if ($read !== [] || $write !== []) {
				if (PHP_OS_FAMILY !== 'Windows' && @stream_select($read, $write, $except, 0, 20000) === false) {
					return;
				}

				if ($write !== []) {
					$this->writeInput();
				}

				foreach ([1, 2] as $index) {
					if (isset($this->pipes[$index]) && in_array($this->pipes[$index], $read, true)) {
						$this->readPipe($index);
					}
				}
			} else {
				usleep(10000);
			}

			$status = proc_get_status($this->child);

			if (!$status['running']) {
				foreach ([1, 2] as $index) {
					while (isset($this->pipes[$index]) && $this->readPipe($index)) {
					}
				}
				$this->finish($status);
			}
		} catch (Throwable $e) {
			$this->abort();

			throw $e;
		} finally {
			$this->pumping = false;
		}
	}

	private function finish(array $status): void {
		foreach (array_keys($this->pipes) as $i) {
			$this->closePipe($i);
		}
		proc_close($this->child);
		$this->child = null;
		$this->relay = $this->chunks = null;
		$this->exit  = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
	}

	private function abort(): void {
		if (is_resource($this->child)) {
			proc_terminate($this->child, 9);

			// Wait for the kernel to publish the termination signal before reaping.
			do {
				usleep(1000);
				$status = proc_get_status($this->child);
			} while ($status['running']);
			$this->finish($status);
		}
	}

	private function enforceLimit(): void {
		if ($this->timeout !== null && $this->timeout > 0 && microtime(true) - $this->started > $this->timeout) {
			$this->abort();

			throw new CactiProcessTimeout('Process exceeded its time limit');
		}
	}

	/** Serve the child until it ends and return its exit status, or 128 plus the signal that ended it. */
	public function awaitExit(): int {
		if ($this->pumping || $this->started === null) {
			throw new LogicException('Cannot wait before the launch or inside the output relay');
		}

		while (is_resource($this->child)) {
			$this->pump();
		}

		return $this->exit ?? -1;
	}

	/** Safe in a signal handler: a child that has already ended is left alone. */
	public function sendSignal(int $signal): void {
		if (is_resource($this->child)) {
			proc_terminate($this->child, $signal);
		}
	}

	/** Hand the output to the relay only. A child that runs for hours would otherwise fill memory. */
	public function keepNoOutput(): void {
		$this->capture = false;
	}

	/** Everything the child wrote to stdout so far. */
	public function capturedOutput(): string {
		return $this->buffers[self::FROM_STDOUT];
	}

	/** Everything the child wrote to stderr so far. */
	public function capturedErrors(): string {
		return $this->buffers[self::FROM_STDERR];
	}

	/** Whether stdin, stdout and stderr of this process are all a terminal. */
	public static function terminalAvailable(): bool {
		return defined('STDIN') && stream_isatty(STDIN) && stream_isatty(STDOUT) && stream_isatty(STDERR);
	}

	/** Let the child read and write the terminal itself instead of going through pipes. */
	public function handOverTerminal(): void {
		$this->terminal = true;
	}
}
