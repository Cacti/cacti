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
require_once(__DIR__ . '/csrf_refused_get.php');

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

	$url = csrf_timeout_redirect_url();

	header('Location: ' . $url);
	csrf_log(__FUNCTION__, 'Timeout, redirecting to ' . $url);
	exit;
}

/**
 * Returns the URL a CSRF timeout sends the browser back to. The browser follows the redirect
 * with a GET, so for any other method the action named in the query string is dropped: it can be
 * POST-only, and a GET of it is answered with an empty 405.
 *
 * @return string The validated local URL.
 */
function csrf_timeout_redirect_url() {
	$url    = validate_redirect_url($_SERVER['REQUEST_URI']);
	$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
	$parts  = explode('?', $url, 2);

	if ($method === 'GET' || $method === 'HEAD' || !isset($parts[1])) {
		return $url;
	}

	$kept = array();

	foreach (explode('&', $parts[1]) as $pair) {
		$name = urldecode(explode('=', $pair, 2)[0]);

		if ($pair !== '' && $name !== 'action') {
			$kept[] = $pair;
		}
	}

	return $parts[0] . (cacti_sizeof($kept) ? '?' . implode('&', $kept) : '');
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
