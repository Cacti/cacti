<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Process;

require_once __DIR__ . '/Process.php';

final class CactiProcessException extends \RuntimeException {
}

/** One-shot API for procedural callers. Only named environment variables are inherited. */
final readonly class CactiProcess {
	private function __construct(private int $code, private string $output, private string $errors) {
	}

	/** @param non-empty-list<string> $argv
	 * @param array{env?:array<int|string,string>,timeout?:float,cwd?:string,input?:mixed,expected_exit_codes?:list<int>} $options
	 */
	public static function capture(array $argv, array $options = []): self {
		$environment = [];

		foreach ($options['env'] ?? [] as $key => $value) {
			if (is_int($key)) {
				$environment[$value] = getenv($value);
			} else {
				$environment[$key] = $value;
			}
		}

		try {
			$process = new Process($argv, $options['cwd'] ?? null, $environment, $options['input'] ?? null, $options['timeout'] ?? 60, inheritEnvironment: false);
			$process->launch();
			$code = $process->awaitExit();
		} catch (\RuntimeException $e) {
			throw new CactiProcessException($e->getMessage(), 0, $e);
		}

		if (!in_array($code, $options['expected_exit_codes'] ?? [0], true)) {
			throw new CactiProcessException("Command exited with status $code", $code);
		}

		return new self($code, $process->capturedOutput(), $process->capturedErrors());
	}

	public function exitCode(): int {
		return $this->code;
	}

	public function stdout(): string {
		return $this->output;
	}

	public function stderr(): string {
		return $this->errors;
	}

	/** @return list<string> */
	public function outputLines(): array {
		$lines = explode("\n", $this->output);

		if (end($lines) === '') {
			array_pop($lines);
		}

		return array_map(static fn (string $line): string => rtrim($line), $lines);
	}
}
