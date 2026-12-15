<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Process;

// Loaded only in isolated tests. Keep child startup, select and reaping real.
function fread($stream, int $length): string|false {
	if ($stream === ($GLOBALS['failedInput'] ?? null)) {
		return false;
	}

	return \fread($stream, $length);
}
function fwrite($stream, string $bytes, int $length): int|false {
	if ($GLOBALS['brokenPipe'] ?? false) {
		return false;
	}

	return \fwrite($stream, $bytes, $length);
}
function stream_select(&$read, &$write, &$except, $seconds, $micros): int|false {
	if ($GLOBALS['interrupted'] ?? false) {
		$GLOBALS['interrupted'] = false;

		return false;
	}

	return \stream_select($read, $write, $except, $seconds, $micros);
}
