<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

/**
 * How a command ended.
 *
 * $error is null when it ended with status 0, or one of the codes CactiProcess
 * documents. Whatever the command wrote before it ended is always filled in.
 */
final readonly class CactiProcessResult {
	/**
	 * @param string|null $error     A stable error code.
	 * @param int         $exit_code The exit status, or 128 plus the signal that ended the command.
	 * @param string      $output    What it wrote to its output stream.
	 * @param string      $errors    What it wrote to its error stream; empty when the streams were merged.
	 */
	public function __construct(
		public ?string $error,
		public int $exit_code,
		public string $output = '',
		public string $errors = ''
	) {
	}

	/**
	 * The output by line, without trailing whitespace: the array PHP's exec function fills.
	 *
	 * @return list<string> The lines, none when there was no output.
	 */
	public function lines() : array {
		if ($this->output === '') {
			return [];
		}

		$output = str_ends_with($this->output, "\n") ? substr($this->output, 0, -1) : $this->output;

		return array_map(rtrim(...), explode("\n", $output));
	}
}

/**
 * Run a command without a shell and wait for it to end.
 *
 * Each argument reaches the command as it is, so nothing needs escaping. The
 * command gets a small environment, not this process's own: see ENVIRONMENT.
 *
 * Error codes:
 *   not_started  the command was not found or could not be started
 *   timed_out    it ran past the time limit and was stopped
 *   failed       it ended with a status other than 0, or by a signal
 *
 * A command that leaves a background process behind is done when it ends
 * itself; that process is neither awaited nor stopped.
 */
final class CactiProcess {
	/** Variables a command always gets when they are set here. */
	private const ENVIRONMENT = ['PATH', 'HOME', 'LANG', 'LC_ALL', 'TZ', 'TMPDIR', 'SystemRoot', 'SystemDrive', 'ComSpec', 'PATHEXT', 'TEMP', 'TMP'];

	/** Exit statuses that timeout(1) and the shells give these two cases. */
	private const TIMED_OUT = 124, NOT_FOUND = 127;

	/** Seconds a command has to end after SIGTERM, before SIGKILL. */
	private const GRACE = 1.0;

	/** PHP cannot poll a pipe on Windows, so the output goes through files there. */
	private static bool $use_files = PHP_OS_FAMILY === 'Windows';

	/**
	 * Run a command.
	 *
	 * @param list<string>              $command      The program and its arguments.
	 * @param array<int|string, string> $env          More environment: 'NAME' => 'value' sets a variable, a plain 'NAME' passes on the one set here.
	 * @param float|null                $timeout      Seconds it may run, null for no limit.
	 * @param string|null               $cwd          The directory to run it in, null for the current one.
	 * @param string                    $input        What it reads from its input stream.
	 * @param bool                      $merge_errors Put its error stream into $output in the order written, like 2>&1.
	 * @param int|null                  $output_limit Keep only this many bytes from the end of each stream, null for all.
	 *
	 * @throws InvalidArgumentException When $timeout or $output_limit is not above zero.
	 *
	 * @return CactiProcessResult The result.
	 */
	public static function run(array $command, array $env = [], ?float $timeout = 60.0, ?string $cwd = null, string $input = '', bool $merge_errors = false, ?int $output_limit = null) : CactiProcessResult {
		if (($timeout !== null && $timeout <= 0) || ($output_limit !== null && $output_limit <= 0)) {
			throw new InvalidArgumentException('The time and output limits must be above zero.');
		}

		$files = [];
		$pipes = [];

		try {
			$child = self::start($command, self::environment($env), $cwd, $merge_errors, $pipes, $files);

			if ($child === null) {
				return new CactiProcessResult('not_started', self::NOT_FOUND);
			}

			return self::wait($child, $pipes, $timeout, $input, $output_limit, $files !== []);
		} finally {
			array_map(unlink(...), $files);
		}
	}

	/**
	 * @param array<int|string, string> $env
	 *
	 * @return array<string, string>
	 */
	private static function environment(array $env) : array {
		$values = [];

		foreach (self::ENVIRONMENT as $name) {
			$values[$name] = getenv($name);
		}

		foreach ($env as $name => $value) {
			if (is_int($name)) {
				$values[$value] = getenv($value);
			} else {
				$values[$name] = $value;
			}
		}

		return array_filter($values, is_string(...));
	}

	/**
	 * @param list<string>          $command
	 * @param array<string, string> $environment
	 * @param array<int, resource>  $pipes       Set to the streams of the child by descriptor.
	 * @param list<string>          $files       Set to the temporary files to remove.
	 *
	 * @return resource|null
	 */
	private static function start(array $command, array $environment, ?string $cwd, bool $merge_errors, array &$pipes, array &$files) : mixed {
		// disable_functions can take it away
		if (!function_exists('proc_open')) {
			return null;
		}

		$streams = [['pipe', 'r'], ['pipe', 'w'], $merge_errors ? ['redirect', 1] : ['pipe', 'w']];
		$readers = [];

		if (self::$use_files) {
			foreach ($merge_errors ? [1] : [1, 2] as $index) {
				$file = tempnam(sys_get_temp_dir(), 'cacti_');

				if ($file === false) {
					return null;
				}

				$files[] = $file;
				$reader  = fopen($file, 'rb');

				if ($reader === false) {
					return null;
				}

				$readers[$index] = $reader;
				$streams[$index] = ['file', $file, 'w'];
			}
		}

		try {
			// @phpstan-ignore argument.type (its signature leaves out the ['redirect', 1] form)
			$child = @proc_open($command, $streams, $pipes, $cwd, $environment, ['bypass_shell' => true]);
		} catch (ValueError) {
			// an empty command, or a NUL byte in an argument
			return null;
		}

		if ($child === false) {
			return null;
		}

		$pipes += $readers;

		foreach ($pipes as $pipe) {
			stream_set_blocking($pipe, false);
		}

		return $child;
	}

	/**
	 * Serve all streams together, so that a full one cannot hold up the command.
	 *
	 * @param resource             $child
	 * @param array<int, resource> $pipes
	 */
	private static function wait(mixed $child, array $pipes, ?float $timeout, string $input, ?int $output_limit, bool $files) : CactiProcessResult {
		$output    = [1 => '', 2 => ''];
		$deadline  = $timeout === null ? INF : self::now() + $timeout;
		$signal    = 15;
		$timed_out = false;

		do {
			// Asked before reading: everything written before the end is then read below.
			$status = proc_get_status($child);

			if ($status['running'] && self::now() >= $deadline) {
				proc_terminate($child, $signal);

				$timed_out = true;
				$signal    = 9;
				$deadline  = self::now() + self::GRACE;
			}

			if (isset($pipes[0])) {
				$written = @fwrite($pipes[0], $input, 65536);
				$input   = $written === false ? '' : substr($input, $written);

				// all written, or the command closed its input
				if ($input === '') {
					fclose($pipes[0]);
					unset($pipes[0]);
				}
			}

			// One read at a time keeps the time limit in reach of a command that never
			// stops writing. What is left at the end fits in a pipe, 1 MiB at most.
			$reads = $status['running'] ? 1 : ($files ? PHP_INT_MAX : 16);

			foreach ([1, 2] as $index) {
				for ($i = 0; $i < $reads && isset($pipes[$index]) && ($bytes = (string) stream_get_contents($pipes[$index], 65536)) !== ''; $i++) {
					$output[$index] .= $bytes;

					if ($output_limit !== null) {
						$output[$index] = substr($output[$index], -$output_limit);
					}
				}

				if (isset($pipes[$index]) && !$files && feof($pipes[$index])) {
					fclose($pipes[$index]);
					unset($pipes[$index]);
				}
			}

			if ($status['running']) {
				self::pause($pipes, $files);
			}
		} while ($status['running']);

		array_map(fclose(...), $pipes);
		proc_close($child);

		$exit_code = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];

		return match (true) {
			$timed_out                     => new CactiProcessResult('timed_out', self::TIMED_OUT, $output[1], $output[2]),
			$exit_code === 0               => new CactiProcessResult(null, 0, $output[1], $output[2]),
			$exit_code === self::NOT_FOUND => new CactiProcessResult('not_started', $exit_code, $output[1], $output[2]),
			default                        => new CactiProcessResult('failed', $exit_code, $output[1], $output[2]),
		};
	}

	/**
	 * Wait a moment for a stream to be ready.
	 *
	 * @param array<int, resource> $pipes
	 */
	private static function pause(array $pipes, bool $files) : void {
		$read   = array_intersect_key($pipes, [1 => true, 2 => true]);
		$write  = array_intersect_key($pipes, [0 => true]);
		$except = null;

		if ($files || $read + $write === []) {
			usleep(10000);
		} else {
			// A signal can interrupt it, which is no reason to stop waiting.
			@stream_select($read, $write, $except, 0, 50000);
		}
	}

	/** Seconds on a clock that does not jump when the system time is set. */
	private static function now() : float {
		return hrtime(true) / 1e9;
	}
}
