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
  | Cacti: The Complete RRDTool-based Graphing Solution                     |
  +-------------------------------------------------------------------------+
  | This code is designed, written, and maintained by the Cacti Group. See  |
  | about.php and/or the AUTHORS file for specific developer information.   |
  +-------------------------------------------------------------------------+
  | http://www.cacti.net/                                                   |
  +-------------------------------------------------------------------------+
*/

/*
 * The refused-GET redirect for POST-only actions.  Kept apart from csrf.php
 * and free of side effects so it can be loaded on its own.
 */

/**
 * Decide where a refused GET of a POST-only action may be sent instead.
 *
 * Pressing F5 while the address bar holds a POST-only URL such as
 * host.php?action=save re-sends it as a GET, which the POST guards refuse.
 * For a top-level browser page load that refusal is a blank page, so the
 * request is sent to the bare script instead.  Everything else keeps the
 * refusal: other methods, XHR and header=false partial loads, a request for
 * the bare script itself (no query string, so no redirect loop), fetch
 * metadata that is not a document navigation, and clients that do not accept
 * HTML.
 *
 * The target is SCRIPT_NAME, set by the server, never REQUEST_URI or Host,
 * and only a plain absolute path to a .php file is accepted, so the redirect
 * is same-origin and drops the query string that named the action.
 *
 * @param array $server The $_SERVER values for the request.
 * @param array $get    The $_GET values for the request.
 *
 * @return string The path to redirect to, or '' to keep the refusal.
 */
function csrf_refused_get_redirect_target($server, $get) {
	$method = isset($server['REQUEST_METHOD']) ? strtoupper((string) $server['REQUEST_METHOD']) : '';

	if ($method !== 'GET' && $method !== 'HEAD') {
		return '';
	}

	if (isset($server['HTTP_X_REQUESTED_WITH']) && strtolower((string) $server['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
		return '';
	}

	if (isset($get['header']) && $get['header'] === 'false') {
		return '';
	}

	// Without a query string the request is already the bare script.  Some
	// scripts require POST even there, so redirecting would loop.
	if (empty($get)) {
		return '';
	}

	if (isset($server['HTTP_SEC_FETCH_MODE']) && $server['HTTP_SEC_FETCH_MODE'] !== 'navigate') {
		return '';
	}

	if (isset($server['HTTP_SEC_FETCH_DEST']) && $server['HTTP_SEC_FETCH_DEST'] !== 'document') {
		return '';
	}

	if (!isset($server['HTTP_ACCEPT']) || stripos((string) $server['HTTP_ACCEPT'], 'text/html') === false) {
		return '';
	}

	$script = isset($server['SCRIPT_NAME']) ? (string) $server['SCRIPT_NAME'] : '';

	if (!preg_match('#^(/[A-Za-z0-9_.~-]+)+\.php$#D', $script)) {
		return '';
	}

	return $script;
}

/**
 * Redirect a refused browser GET of a POST-only action to the bare script.
 *
 * Returns without output when the refusal should stand; otherwise sends a 303
 * to the script path and exits, so the POST-only action is never run.
 *
 * @return void No value is returned.
 */
function csrf_redirect_refused_get() {
	$target = csrf_refused_get_redirect_target($_SERVER, $_GET);

	if ($target === '' || headers_sent()) {
		return;
	}

	header('Location: ' . $target, true, 303);
	exit;
}
