<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

// Replace the external RRD processor in an isolated command invocation.
final class spikekill {
	public bool $debug  = false;
	public bool $html   = true;
	public bool $backup = false;
	public bool $dryrun = false;

	public function __construct(public string $file, public string $method, public string $avgnan, public string $stddev, public string $start, public string $end, public string $number, public string $filter, public string $max) {
	}

	public function remove_spikes(): bool {
		return $this->file !== '';
	}

	public function get_errors(): string {
		return 'Missing RRD';
	}

	public function get_output(): string {
		return json_encode($this, JSON_THROW_ON_ERROR);
	}
}
