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

require_once($config['include_path'] .'/vendor/csrf/csrf-conf.php');

/* cross site request forgery library */
function csrf_startup() {
	global $config;

	if ($config['is_web']) {
		/* If you need to debug CSRF, uncomment the following line */
		//csrf_conf('log_file', dirname(read_config_option('path_cactilog')) . '/csrf.log');
		if (!empty($config['path_csrf_secret'])) {
			csrf_conf('path_secret', $config['path_csrf_secret']);
		}

		csrf_conf('rewrite-js', $config['url_path'] . 'include/vendor/csrf/csrf-magic.js');
		csrf_conf('callback', 'csrf_error_callback');
		csrf_conf('expires', 7200);
	} else {
		csrf_conf('disable',true);
	}
}

function csrf_error_callback() {
	//Resolve session fixation for PHP 5.4
	session_regenerate_id();
	raise_message('csrf_timeout');
	ob_end_clean();
	header('Location: ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	csrf_log(__FUNCTION__, 'Timeout, redirecting to ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	exit;
}

/**
 * Decide where a refused GET of a POST-only action may be sent instead.
 *
 * Pressing F5 while the address bar holds a POST-only URL such as
 * host.php?action=save re-sends it as a GET, which the POST guards refuse.
 * For a top-level browser page load that refusal is a blank page, so the
 * request is sent to the bare script instead.  Everything else keeps the
 * refusal: other methods, XHR and header=false partial loads, fetch metadata
 * that is not a document navigation, and clients that do not accept HTML.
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

/**
 * Reject state changes transported through a URL or an unsupported method.
 * csrf-magic validates the token before page dispatch for every POST request.
 * A browser reload of such a URL is redirected to the bare script instead of
 * being left on a blank error page; see csrf_redirect_refused_get().
 */
function csrf_require_post() {
	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
		/* Test fixtures and plugins sometimes load this function on its own. */
		if (function_exists('csrf_redirect_refused_get')) {
			csrf_redirect_refused_get();
		}

		header('Allow: POST');
		http_response_code(405);
		exit;
	}
}

include_once($config['include_path'] . '/vendor/csrf/csrf-magic.php');
