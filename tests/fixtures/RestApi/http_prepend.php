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
 */

/*
 * Loads the installed Cacti and the REST API for tests/phpunit-rest-api-http.xml.
 *
 * This is an auto_prepend_file, not a PHPUnit bootstrap: PHPUnit includes a
 * bootstrap inside a method, where the variables of include/global.php would
 * not be global.
 */

// Pest sets this before it loads Composer's autoloader, which registers the
// printer. Cacti loads the autoloader first here, and nothing would be printed.
$_SERVER['COLLISION_PRINTER'] = 'DefaultPrinter';

// Records coverage where the coverage jobs ask for it, and does nothing elsewhere.
require_once dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';

require_once dirname(__DIR__, 3) . '/include/cli_check.php';
require_once CACTI_PATH_BASE . '/api/include/rest/loader.php';
