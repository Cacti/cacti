<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Global callbacks the Log Viewer page names as strings, for LogViewerPagesProbe.php.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

function clog_regex_parser($matches) {
	return $matches[0];
}
