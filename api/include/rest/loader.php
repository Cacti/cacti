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
 * Loads the REST API.  The files only declare functions, classes and
 * constants, so including them does nothing by itself.
 */

foreach (['functions', 'response', 'context', 'filter', 'acl', 'registry', 'builtin', 'query', 'export', 'proto', 'openapi', 'ratelimit', 'router', 'write', 'operations', 'mutations', 'batch', 'monitoring', 'dispatch'] as $rest_api_file) {
	require_once(__DIR__ . '/' . $rest_api_file . '.php');
}

unset($rest_api_file);
