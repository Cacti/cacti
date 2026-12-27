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

include __DIR__ . '/../include/null_session.php';

/* An API request carries its key every time: include/global.php sees this and
 * starts neither the database session nor the browser form guard. */
define('CACTI_API_REQUEST', true);

include __DIR__ . '/../include/db_functions.php';
include __DIR__ . '/../include/arrays.php';
include __DIR__ . '/../../include/global.php';
include __DIR__ . '/../include/router.php';

// a PHP warning belongs in the log; printed before the answer it would break its JSON
ini_set('display_errors', '0');

$_SESSION = [];

header_remove('Set-Cookie');
header_remove('Last-Modified');
header_remove('X-Powered-By');

$client_ip = get_client_addr();
$path      = api_request_path($_SERVER, $_GET);

// route is the path of a server without PATH_INFO, not a parameter of the endpoint
$request = Request::fromGlobals()->withPath($path)->withQuery(array_diff_key($_GET, ['route' => '']));

/* The API is off until an administrator enables it; while it is off every
 * request gets the same empty 404. */
$response = api_respond(api_router(), $request, api_enabled(read_config_option('api_enabled')), read_config_option('api_developer_mode') === 'on');

// a plugin hook may have set a cookie while the request was served
header_remove('Set-Cookie');

$response->send();
