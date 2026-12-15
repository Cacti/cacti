<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * header() for a form save loaded into this namespace, so a probe can read the
 * address that the save redirects to; every other call falls back to the
 * global fixture functions.
 */

namespace ProbeRedirect;

function header($value) {
	$GLOBALS['probe_out']['location'] = $value;
}

function get_hash_vdef($id, $type = '') {
	return 'hash';
}
