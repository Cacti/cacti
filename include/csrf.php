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
			$secret = cacti_csrf_bootstrap_secret();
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
 * Returns the secret of a site that has none yet: a new installation, or one upgraded from a
 * release that kept the secret in a file. The secret is stored in the settings table at first
 * need, and the installer's last step keeps a secret it finds there. A secret kept in the
 * session alone does not reach the request that posts the sign-in form when sessions are
 * stored in the database, because a session without a signed-in user has no row there. Used
 * as part of Cacti's include functionality.
 *
 * @return string The secret.
 */
function cacti_csrf_bootstrap_secret() {
	global $config;

	$secret = read_config_option('csrf_secret', true);

	if (!cacti_csrf_secret_is_valid($secret)) {
		/* A valid secret that another request stored first is kept, so both use the same one.
		   The length is counted in bytes, as cacti_csrf_secret_is_valid() counts it. Not
		   logged: a failure message can echo the value. */
		db_execute_prepared('INSERT INTO settings
			(name, value)
			VALUES (?, ?)
			ON DUPLICATE KEY UPDATE value = IF(LENGTH(value) BETWEEN 32 AND 4096, value, VALUES(value))',
			array('csrf_secret', csrf_generate_secret()), false);

		$secret = read_config_option('csrf_secret', true);
	}

	if (cacti_csrf_secret_is_valid($secret)) {
		return $secret;
	}

	/* The settings table did not take the secret: keep one for this session. If a form
	   is then refused, csrf_error_callback() reports it. */
	$config['csrf_secret_unstored'] = true;

	if (empty($_SESSION['cacti_bootstrap_csrf_secret'])) {
		$_SESSION['cacti_bootstrap_csrf_secret'] = csrf_generate_secret();
	}

	return $_SESSION['cacti_bootstrap_csrf_secret'];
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
	global $config;

	/* Reported without the secret, and once for a session that is kept. A request for a
	   page never writes the line. */
	if (!empty($config['csrf_secret_unstored']) && empty($_SESSION['cacti_csrf_secret_reported'])) {
		$_SESSION['cacti_csrf_secret_reported'] = true;

		cacti_log('WARNING: The CSRF secret could not be stored in the settings table. Forms can be refused until it is stored; run cli/refresh_csrf.php to store it.', false, 'WEBUI');
	}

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

	$url = csrf_timeout_redirect_url();

	header('Location: ' . $url);
	csrf_log(__FUNCTION__, 'Timeout, redirecting to ' . $url);
	exit;
}

/**
 * Returns the URL a CSRF timeout sends the browser back to. The browser follows the redirect
 * with a GET, so for any other method the action named in the query string is dropped: it can be
 * POST-only, and a GET of it is answered with an empty 405. Used as part of Cacti's include
 * functionality.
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
