<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);

/*
 * The script that ExporterCommands.php runs in this namespace sees a web SAPI. An unqualified PHP_SAPI or
 * http_response_code() in it resolves here first, so its own guard runs and the status it sets is printed.
 */
namespace CactiExporterWebSapi;

const PHP_SAPI = 'fpm-fcgi';

function http_response_code(int $code = 0) : int|bool {
	print 'HTTP ' . $code . "\n";

	return true;
}
