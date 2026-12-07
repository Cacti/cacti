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
		$secret = '';

		$external_secret = !empty($config['path_csrf_secret']);
		if ($external_secret) {
			$secret = cacti_csrf_read_external_secret($config['path_csrf_secret']);

			/* The file can be missing, unreadable, too short, inside the Cacti
			 * directory, or hold the secret once shipped with Cacti, which
			 * older installers copied there. An install upgraded in place has
			 * not run the installer to fix it, so until the installer or
			 * cli/refresh_csrf.php writes a usable file, use this install's
			 * own secret rather than refuse every page. */
			if ($secret === '' && !cacti_csrf_install_pending()) {
				/* warn at most once an hour, as requests without a session cookie would repeat it */
				if ((int) read_config_option('csrf_external_secret_alert', true) < time() - 3600) {
					set_config_option('csrf_external_secret_alert', time());

					cacti_log('WARNING: The CSRF secret file named by $path_csrf_secret is missing, unreadable or unusable.  Using the secret stored in settings.  Run cli/refresh_csrf.php to replace the file.', false, 'SYSTEM');
				}

				$external_secret = false;
			}
		}

		if (!$external_secret) {
			$secret = read_config_option('csrf_secret', true);

			/* An install upgraded in place has no stored secret until the
			 * installer runs, so create its own secret on first use. */
			if (!cacti_csrf_secret_is_valid($secret) && !cacti_csrf_install_pending()) {
				$secret = cacti_csrf_create_install_secret($secret);
			}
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
			die('ERROR: The Cacti CSRF secret is unavailable or invalid.');
		}

		csrf_conf('secret', $secret);
		csrf_conf('hash', 'sha256');
		csrf_conf('rewrite-js', $config['url_path'] . 'include/vendor/csrf/csrf-magic.js');
		csrf_conf('callback', 'csrf_error_callback');
		csrf_conf('expires', 7200);
	} else {
		csrf_conf('disable',true);
	}
}

/**
 * Tells whether the installer or a database upgrade is still to run.
 */
function cacti_csrf_install_pending() {
	global $config;

	return defined('IN_CACTI_INSTALL') ||
		(defined('CACTI_VERSION') && isset($config['cacti_db_version']) && $config['cacti_db_version'] !== CACTI_VERSION);
}

/**
 * Replace the missing or unusable stored secret with a new one for this
 * install, and return the stored secret. Returns '' when the database cannot
 * be written, so the caller falls back to a per-session secret.
 *
 * @param mixed $stale The unusable value read from settings, '' when missing.
 */
function cacti_csrf_create_install_secret($stale) {
	global $config;

	if (isset($config['connection']) && $config['connection'] != 'online') {
		return '';
	}

	/* replace only the value this request read, so concurrent first requests
	 * keep the secret whichever of them stored first */
	db_execute_prepared('INSERT INTO settings (name, value)
		VALUES (?, ?)
		ON DUPLICATE KEY UPDATE value = IF(value = ?, VALUES(value), value)',
		array('csrf_secret', csrf_generate_secret(), (string) $stale));

	$secret = read_config_option('csrf_secret', true);

	return cacti_csrf_secret_is_valid($secret) ? $secret : '';
}

/**
 * Read a packager-managed CSRF secret from outside the Cacti document root.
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

function cacti_csrf_secret_is_valid($secret) {
	return is_string($secret) && strlen($secret) >= 32 && strlen($secret) <= 4096 && !cacti_csrf_secret_is_shipped($secret);
}

/**
 * Tells whether a secret is one Cacti once shipped in
 * include/vendor/csrf/csrf-secret.php, which every copy of that release shares.
 */
function cacti_csrf_secret_is_shipped($secret) {
	foreach (array('5829483104da972116dde2a1e1e444d52df679c0', 'beb40b5dfd338db7b70095452841717a80ad0bdc') as $shipped) {
		if (is_string($secret) && hash_equals($shipped, trim($secret))) {
			return true;
		}
	}

	return false;
}

/**
 * Decode the wrapper written by older refresh_csrf.php versions while also
 * accepting packager-managed raw secrets.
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
 * Preserve the installer's historical support for a configured directory.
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
 * Ensure an external secret resolves to a pre-existing directory outside the
 * Cacti document root.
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

function csrf_error_callback() {
	/* replace the session id and discard the old session, so the failed
	 * session id cannot be used again */
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_regenerate_id(true);
	}
	raise_message('csrf_timeout');
	ob_end_clean();
	header('Location: ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	csrf_log(__FUNCTION__, 'Timeout, redirecting to ' . validate_redirect_url($_SERVER['REQUEST_URI']));
	exit;
}

/**
 * Reject state changes transported through a URL or an unsupported method.
 * csrf-magic validates the token before page dispatch for every POST request.
 */
function csrf_require_post() {
	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
		header('Allow: POST');
		http_response_code(405);
		exit;
	}
}

include_once($config['include_path'] . '/vendor/csrf/csrf-magic.php');
