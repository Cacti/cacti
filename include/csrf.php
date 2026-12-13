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

/**
 * Cross site request forgery library. Used as part of Cacti's include functionality.
 *
 * @return void No value is returned.
 */
function csrf_startup() {
	global $config;

	if ($config['is_web']) {
		/* If you need to debug CSRF, uncomment the following line */
		//csrf_conf('log_file', dirname(read_config_option('path_cactilog')) . '/csrf.log');
		$secret = '';

		$external_secret = !empty($config['path_csrf_secret']);
		if ($external_secret) {
			$secret = cacti_csrf_read_external_secret($config['path_csrf_secret']);
		} else {
			$secret = read_config_option('csrf_secret', true);
		}

		/* Bootstrap clean installs without writing beneath the document root. */
		if (!cacti_csrf_secret_is_valid($secret) && (!$external_secret || cacti_csrf_install_pending())) {
			if (empty($_SESSION['cacti_bootstrap_csrf_secret'])) {
				$_SESSION['cacti_bootstrap_csrf_secret'] = csrf_generate_secret();
			}

			$secret = $_SESSION['cacti_bootstrap_csrf_secret'];
		}

		if (!cacti_csrf_secret_is_valid($secret)) {
			http_response_code(500);
			die('ERROR: The configured external Cacti CSRF secret is unavailable or invalid.');
		}

		csrf_conf('secret', $secret);
		csrf_conf('hash', 'sha256');
		csrf_conf('url_path', $config['url_path']);
		csrf_conf('rewrite-js', $config['url_path'] . 'include/vendor/csrf/csrf-magic.js');
		csrf_conf('callback', 'csrf_error_callback');
		csrf_conf('expires', 7200);
	} else {
		csrf_conf('disable',true);
	}
}

/**
 * Handles the cacti CSRF install pending. Used as part of Cacti's include functionality.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_csrf_install_pending() {
	global $config;

	return defined('IN_CACTI_INSTALL') ||
		(defined('CACTI_VERSION') && isset($config['cacti_db_version']) && $config['cacti_db_version'] !== CACTI_VERSION);
}

/**
 * Read a packager-managed CSRF secret from outside the Cacti document root. Used as part of
 * Cacti's include functionality.
 *
 * @param mixed $path The path.
 *
 * @return string The resulting string.
 */
function cacti_csrf_read_external_secret($path) {
	$path = cacti_csrf_external_secret_path($path);
	if (!cacti_csrf_external_path_is_safe($path) || !is_file($path)) {
		return '';
	}

	$secret = @file_get_contents($path, false, null, 0, 4097);
	if (!is_string($secret)) {
		return '';
	}

	$secret = cacti_csrf_parse_secret_contents($secret);

	return cacti_csrf_secret_is_valid($secret) ? $secret : '';
}

/**
 * Handles the cacti CSRF secret is valid. Used as part of Cacti's include functionality.
 *
 * @param mixed $secret The secret.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_csrf_secret_is_valid($secret) {
	return is_string($secret) && strlen($secret) >= 32 && strlen($secret) <= 4096;
}

/**
 * Decode the wrapper written by older refresh_csrf.php versions while also accepting
 * packager-managed raw secrets. Used as part of Cacti's include functionality.
 *
 * @param mixed $secret The secret.
 *
 * @return string The resulting string.
 */
function cacti_csrf_parse_secret_contents($secret) {
	if (!is_string($secret)) {
		return '';
	}

	$secret = trim($secret);
	if (preg_match('/^<\?php\s+\$secret\s*=\s*[\'\"]([a-f0-9]{32,})[\'\"]\s*;?\s*$/i', $secret, $matches)) {
		return $matches[1];
	}

	/* Never silently use an unparsable PHP wrapper as the secret value. */
	if (strpos($secret, '<?') === 0) {
		return '';
	}

	return $secret;
}

/**
 * Preserve the installer's historical support for a configured directory. Used as part of Cacti's
 * include functionality.
 *
 * @param mixed $path The path.
 *
 * @return mixed The result of the operation, or false on failure.
 */
function cacti_csrf_external_secret_path($path) {
	if (!is_string($path) || $path === '') {
		return $path;
	}

	if (is_dir($path)) {
		$directory = realpath($path);
		$filename = 'csrf-secret.php';
	} else {
		$directory = realpath(dirname($path));
		$filename = basename($path);
	}

	return $directory === false ? $path : $directory . DIRECTORY_SEPARATOR . $filename;
}

/**
 * Ensure an external secret resolves to a pre-existing directory outside the Cacti document root.
 * Used as part of Cacti's include functionality.
 *
 * @param mixed $path The path.
 *
 * @return bool True on success, false otherwise.
 */
function cacti_csrf_external_path_is_safe($path) {
	global $config;
	$path = cacti_csrf_external_secret_path($path);

	if (!is_string($path) || $path === '') {
		return false;
	}

	$base_path = realpath($config['base_path']);
	$secret_dir = realpath(dirname($path));
	if ($base_path === false || $secret_dir === false) {
		return false;
	}

	$base_prefix = rtrim(str_replace('\\', '/', $base_path), '/') . '/';
	$secret_prefix = rtrim(str_replace('\\', '/', $secret_dir), '/') . '/';
	if (stripos($secret_prefix, $base_prefix) === 0) {
		return false;
	}

	if (file_exists($path)) {
		$secret_path = realpath($path);
		if ($secret_path === false) {
			return false;
		}

		$secret_path = str_replace('\\', '/', $secret_path);
		if (stripos($secret_path, $base_prefix) === 0) {
			return false;
		}
	}

	return true;
}

/**
 * Handle a request that failed CSRF validation. The installer runs its steps over JSON, so a
 * plain redirect leaves it stuck on a dead XHR. That branch answers with a scoped payload
 * carrying a fresh token instead, which install.js retries against once. See issue #7343. Used as
 * part of Cacti's include functionality.
 *
 * @return void No value is returned.
 */
function csrf_error_callback() {
	// Resolve session fixation for PHP 5.4
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_regenerate_id(true);
	}

	if (defined('IN_CACTI_INSTALL') && isset($GLOBALS['auth_json']) && $GLOBALS['auth_json'] === true) {
		$response = json_encode(array(
			'error' => 'csrf_timeout',
			'title' => __('Session Expired'),
			'message' => __('Your installer session expired due to inactivity. Reload the installer and try again.'),
			'csrfMagicToken' => csrf_get_tokens(),
		), JSON_INVALID_UTF8_SUBSTITUTE);

		while (ob_get_level()) {
			ob_end_clean();
		}
		http_response_code(403);
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		print $response;
		csrf_log(__FUNCTION__, 'Timeout, returning JSON response for the installer');
		exit;
	}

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
 * Reject state changes transported through a URL or an unsupported method. csrf-magic validates
 * the token before page dispatch for every POST request. A browser reload of such a URL is
 * redirected to the bare script instead of being left on a blank error page; see
 * csrf_redirect_refused_get(). Used as part of Cacti's include functionality.
 *
 * @return void No value is returned.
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
