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

use Cacti\Http\Request;

include __DIR__ . '/../include/db_functions.php';
include __DIR__ . '/../include/arrays.php';
include __DIR__ . '/../../include/global.php';
include __DIR__ . '/../include/router.php';

/* Nothing in the routes authenticates or authorises anything: no route
 * consults a realm, a session or a token, so every endpoint answers whoever
 * reaches it.  ADR 0001 describes what this needs and is not built yet.  Until
 * it is, api_respond() refuses to serve unless an operator has deliberately
 * turned the scaffold on. */
$client_ip = get_client_addr();

api_respond(api_router(), Request::fromGlobals(), api_enabled(read_config_option('api_enabled')), read_config_option('api_developer_mode') === 'on')->send();
