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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Copies back the user_log and rrdcheck rows that the 1.3.0 upgrade set aside,
 * as a registered background process. The upgrade and poller_maintenance.php
 * start it through log_retention_launch_copy(); all of its work is done by
 * log_retention_copy_pending() in lib/log_retention.php. The bootstrap needs a
 * live database, so tests/fixtures/Installer/RrdcheckUserLogKeys.php runs the
 * lines after it.
 */

// @codeCoverageIgnoreStart

error_reporting(E_ALL);

include_once(__DIR__ . '/../include/cli_check.php');
include_once(CACTI_PATH_LIBRARY . '/log_retention.php');
// @codeCoverageIgnoreEnd

ini_set('max_execution_time', '0');

exit(log_retention_copy_pending() ? 0 : 1);
