<?php

declare(strict_types = 1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Console;

// Simulate the first CLI call in an isolated process where Pest already booted Cacti.
function defined(string $name): bool {
	return $name === 'CACTI_PATH_LIBRARY' ? isset($GLOBALS['consoleBootCount']) : \defined($name);
}
