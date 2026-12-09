<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

if (!defined('CACTI_CSP_REPORT_TEST_MODE')) {
	define('CACTI_CSP_REPORT_TEST_MODE', 1);
}

require_once __DIR__ . '/../../lib/csp_report_endpoint.php';

/*
 * csp_report.php over HTTP. The endpoint needs no credentials, so each
 * address may log at most 30 reports a minute. The counters must live in a
 * directory this process owns, must stop logging when that storage is
 * unusable, and must not pile up forever.
 *
 * Each test serves the checkout with php -S, a private sys_temp_dir and a
 * private error log, then counts the CSP-REPORT lines written to the log.
 */

/* A mode from its owner, group and other digits, so the over-permissive
 * directories the endpoint must refuse are built from parts. */
function _cspl_mode($owner, $group, $other) {
	return ($owner << 6) | ($group << 3) | $other;
}

function _cspl_temp_dir() {
	$dir = sys_get_temp_dir() . '/cspl_' . bin2hex(random_bytes(6));
	mkdir($dir, 0700);

	return realpath($dir);
}

function _cspl_remove($path) {
	if (is_link($path) || is_file($path)) {
		unlink($path);
	} elseif (is_dir($path)) {
		foreach (scandir($path) as $entry) {
			if ($entry !== '.' && $entry !== '..') {
				_cspl_remove($path . '/' . $entry);
			}
		}

		rmdir($path);
	}
}

function _cspl_start($sys_temp_dir, $error_log, $ini = array()) {
	$sock = stream_socket_server('tcp://127.0.0.1:0');
	$name = stream_socket_get_name($sock, false);
	fclose($sock);
	$port = (int) substr(strrchr($name, ':'), 1);

	$cmd = escapeshellarg(PHP_BINARY)
		. ' -d ' . escapeshellarg('sys_temp_dir=' . $sys_temp_dir)
		. ' -d ' . escapeshellarg('error_log=' . $error_log)
		. ' -d log_errors=1 -d display_errors=0'
		. implode('', array_map(function ($setting) {
			return ' -d ' . escapeshellarg($setting);
		}, $ini))
		. ' -S 127.0.0.1:' . $port
		. ' -t ' . escapeshellarg(realpath(__DIR__ . '/../..'));

	$proc = proc_open($cmd, array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);

	$deadline = microtime(true) + 5;

	/* Refused connections while the server starts are expected. */
	set_error_handler(function () {
		return true;
	});

	while (microtime(true) < $deadline) {
		$probe = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);

		if ($probe !== false) {
			fclose($probe);
			restore_error_handler();

			return array('proc' => $proc, 'port' => $port, 'pipes' => $pipes);
		}

		usleep(50000);
	}

	restore_error_handler();
	proc_terminate($proc, 9);
	throw new RuntimeException('php -S did not start');
}

function _cspl_stop($server) {
	foreach ($server['pipes'] as $pipe) {
		fclose($pipe);
	}

	proc_terminate($server['proc'], 15);
	proc_close($server['proc']);
}

/* Posts $count valid reports and returns the HTTP status of each. */
function _cspl_post($server, $count) {
	$statuses = array();
	$body     = json_encode(array('csp-report' => array(
		'document-uri'       => 'http://cacti.test/index.php',
		'violated-directive' => 'script-src',
		'blocked-uri'        => 'inline',
	)));

	for ($i = 0; $i < $count; $i++) {
		$ch = curl_init('http://127.0.0.1:' . $server['port'] . '/csp_report.php');
		curl_setopt_array($ch, array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => array('Content-Type: application/csp-report'),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 10,
		));
		curl_exec($ch);
		$statuses[] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	}

	return $statuses;
}

function _cspl_logged($error_log) {
	return is_file($error_log) ? substr_count(file_get_contents($error_log), 'CSP-REPORT') : 0;
}

/* Runs the reports against a fresh server and always cleans up. */
function _cspl_run(callable $prepare, $count, $ini = array()) {
	$work   = _cspl_temp_dir();
	$tmpdir = $prepare($work);
	$log    = $work . '/php.err';

	try {
		$server = _cspl_start($tmpdir, $log, $ini);
	} catch (RuntimeException $e) {
		_cspl_remove($work);

		throw $e;
	}

	$minute = gmdate('YmdHi');

	try {
		$statuses = _cspl_post($server, $count);
	} finally {
		_cspl_stop($server);
	}

	return array(
		'work'       => $work,
		'tmp'        => $tmpdir,
		'statuses'   => $statuses,
		'logged'     => _cspl_logged($log),
		'one_minute' => ($minute === gmdate('YmdHi')),
	);
}

test('each address logs at most 30 reports a minute and always gets 204', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp', 0700);

		return $work . '/tmp';
	}, 40);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));
		/* A minute boundary inside the run opens a second bucket. */
		if ($run['one_minute']) {
			expect($run['logged'])->toBe(30);
		} else {
			expect($run['logged'])->toBeGreaterThanOrEqual(30)->toBeLessThan(40);
		}
	} finally {
		_cspl_remove($run['work']);
	}
});

test('reports are dropped, not logged without a cap, when counter storage cannot be created', function () {
	$run = _cspl_run(function ($work) {
		/* A path below a regular file can never be created, even by root. */
		touch($work . '/not-a-directory');

		return $work . '/not-a-directory/tmp';
	}, 40);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));
		expect($run['logged'])->toBe(0);
	} finally {
		_cspl_remove($run['work']);
	}
});

test('reports are dropped when the counter directory has been replaced by a link', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp', 0700);
		mkdir($work . '/elsewhere', 0700);
		symlink($work . '/elsewhere', $work . '/tmp/cacti_csp');

		return $work . '/tmp';
	}, 40);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));
		expect($run['logged'])->toBe(0);
		expect(scandir($run['work'] . '/elsewhere'))->toBe(array('.', '..'));
	} finally {
		_cspl_remove($run['work']);
	}
});

test('counters stay out of the shared temp directory and stale ones are pruned', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp/cacti_csp', 0700, true);
		file_put_contents($work . '/tmp/cacti_csp/stale', '30');
		touch($work . '/tmp/cacti_csp/stale', time() - 600);

		return $work . '/tmp';
	}, 300);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));

		/* Nothing but the owned counter directory may appear beside other
		 * users' files, where its name could be predicted and pre-created. */
		expect(array_values(array_diff(scandir($run['tmp']), array('.', '..'))))->toBe(array('cacti_csp'));

		/* One request in twenty prunes; 300 requests leave a chance of about
		 * 2e-7 that no sweep ran. */
		expect(file_exists($run['tmp'] . '/cacti_csp/stale'))->toBeFalse();
	} finally {
		_cspl_remove($run['work']);
	}
});

test('reports are dropped when the counter directory is group or world writable', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp/cacti_csp', 0700, true);
		chmod($work . '/tmp/cacti_csp', _cspl_mode(7, 7, 7));

		return $work . '/tmp';
	}, 40);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));
		expect($run['logged'])->toBe(0);
	} finally {
		_cspl_remove($run['work']);
	}
});

test('a link left at a counter path is not written through', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp/cacti_csp', 0700, true);
		touch($work . '/target');

		/* Cover this minute and the next in case the run crosses a boundary. */
		foreach (array(0, 60) as $offset) {
			$bucket = hash('sha256', '127.0.0.1|' . gmdate('YmdHi', time() + $offset));
			symlink($work . '/target', $work . '/tmp/cacti_csp/' . $bucket);
		}

		return $work . '/tmp';
	}, 10);

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));
		expect($run['logged'])->toBe(0);
		expect(file_get_contents($run['work'] . '/target'))->toBe('');
	} finally {
		_cspl_remove($run['work']);
	}
});

test('without the posix functions the limiter still finds its owner on a POSIX host', function () {
	$run = _cspl_run(function ($work) {
		mkdir($work . '/tmp', 0700);

		return $work . '/tmp';
	}, 40, array('disable_functions=posix_getuid,posix_geteuid'));

	try {
		expect(array_unique($run['statuses']))->toBe(array(204));

		if ($run['one_minute']) {
			expect($run['logged'])->toBe(30);
		} else {
			expect($run['logged'])->toBeGreaterThanOrEqual(30)->toBeLessThan(40);
		}
	} finally {
		_cspl_remove($run['work']);
	}
});

test('the counter directory must belong to this process and be private to it', function () {
	$dir = _cspl_temp_dir();
	$uid = fileowner($dir);

	try {
		chmod($dir, 0700);
		expect(csp_report_counter_dir_usable($dir, $uid))->toBeTrue();

		/* Owned by someone else. */
		expect(csp_report_counter_dir_usable($dir, $uid + 1))->toBeFalse();

		/* The process owner could not be determined, as on a host without
		 * the posix functions or file ownership (Windows). */
		expect(csp_report_counter_dir_usable($dir, false))->toBeFalse();

		chmod($dir, 0770);
		expect(csp_report_counter_dir_usable($dir, $uid))->toBeFalse();

		chmod($dir, _cspl_mode(7, 0, 5));
		expect(csp_report_counter_dir_usable($dir, $uid))->toBeFalse();
	} finally {
		chmod($dir, 0700);
		_cspl_remove($dir);
	}
});

test('a counter directory replaced by a link is never usable', function () {
	$dir = _cspl_temp_dir();
	mkdir($dir . '/real', 0700);
	symlink($dir . '/real', $dir . '/link');

	try {
		expect(csp_report_counter_dir_usable($dir . '/link', fileowner($dir . '/real')))->toBeFalse();
	} finally {
		_cspl_remove($dir);
	}
});
