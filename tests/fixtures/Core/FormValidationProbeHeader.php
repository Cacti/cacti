<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * FormValidationProbe.php slices production code into this namespace, so an
 * unqualified header() call records the redirect instead of sending it.
 */

namespace FormProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

function header($location, $replace = true, $code = 0) {
	\probe_header($location);
}

class CactiSecureHeaders {
	public static function getNonceAttribute() {
		return '';
	}
}
