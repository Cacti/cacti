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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
 */

namespace DbReplacedConnectionTest;

use PDO;
use PDOStatement;

/*
 * db_check_reconnect() without a database: which server it connects to, and which
 * connection globals it changes. The connections are objects whose query() fails
 * once they are lost.
 */

function db_connect_real(mixed ...$arguments) : mixed {
	$GLOBALS['db_check_reconnect_calls'][] = $arguments[0] . '/' . $arguments[3];
	$GLOBALS['db_check_reconnect_args'][]  = $arguments;

	return $GLOBALS['db_check_reconnect_new'];
}

function cacti_log(string $message) : void {
	$GLOBALS['db_check_reconnect_log'][] = $message;
}

function syslog(int $priority, string $message) : bool {
	return true;
}

function cacti_sizeof(mixed $array) : int {
	return is_array($array) ? count($array) : 0;
}

$source = (string) file_get_contents(dirname(__DIR__, 3) . '/lib/database.php');

foreach (['db_current_connection', 'db_config_server', 'db_check_reconnect'] as $function) {
	if (preg_match('/^function ' . $function . '\(.*?^}\R/ms', $source, $matches) !== 1) {
		throw new \RuntimeException('Unable to extract ' . $function . '().');
	}

	eval('namespace DbReplacedConnectionTest; use Exception; use PDO; use WeakMap;' . $matches[0]); // nosemgrep: php.lang.security.eval-use.eval-use
}

if (!defined('CACTI_PATH_INCLUDE')) {
	define('CACTI_PATH_INCLUDE', '/nonexistent');
}

const DB_CHECK_RECONNECT_GLOBALS = ['database_hostname', 'database_port', 'database_default', 'database_sessions', 'database_details', 'database_replaced'];

function connection(bool $lost) : PDO {
	return new class($lost) extends PDO {
		public function __construct(public bool $lost) {
		}

		public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs) : PDOStatement|false {
			return $this->lost ? false : new PDOStatement();
		}
	};
}

beforeEach(function () : void {
	$this->saved = array_intersect_key($GLOBALS, array_flip(DB_CHECK_RECONNECT_GLOBALS));
	$this->main  = connection(false);
	$this->other = connection(true);

	$GLOBALS['database_hostname'] = 'main';
	$GLOBALS['database_port']     = 3306;
	$GLOBALS['database_default']  = 'cacti';
	$GLOBALS['database_sessions'] = ['main:3306:cacti' => $this->main, 'other:3306:cacti' => $this->other];
	$GLOBALS['database_details']  = [];
	unset($GLOBALS['database_replaced']);

	foreach (['main' => $this->main, 'other' => $this->other] as $host => $connection) {
		$GLOBALS['database_details'][] = [
			'database_conn'       => $connection, 'database_hostname' => $host, 'database_username' => 'cacti', 'database_password' => 'secret',
			'database_default'    => 'cacti', 'database_type' => 'mysql', 'database_port' => 3306, 'database_retries' => 2,
			'database_ssl'        => false, 'database_ssl_key' => '', 'database_ssl_cert' => '', 'database_ssl_ca' => '',
			'database_ssl_capath' => '', 'database_ssl_verify_server_cert' => false,
		];
	}

	$GLOBALS['db_check_reconnect_new']   = connection(false);
	$GLOBALS['db_check_reconnect_calls'] = $GLOBALS['db_check_reconnect_log'] = $GLOBALS['db_check_reconnect_args'] = [];
});

afterEach(function () : void {
	foreach (DB_CHECK_RECONNECT_GLOBALS as $name) {
		unset($GLOBALS[$name]);
	}

	foreach ($this->saved as $name => $value) {
		$GLOBALS[$name] = $value;
	}

	unset($GLOBALS['db_check_reconnect_new'], $GLOBALS['db_check_reconnect_calls'], $GLOBALS['db_check_reconnect_log'], $GLOBALS['db_check_reconnect_args']);
});

test('a lost second connection is opened again on its own server', function () : void {
	$handle = $this->other;

	expect(db_check_reconnect($handle))->toBeTrue()
		->and($handle)->toBe($GLOBALS['db_check_reconnect_new'])
		->and($GLOBALS['db_check_reconnect_calls'])->toBe(['other/cacti'])
		->and($GLOBALS['database_sessions'])->toBe(['main:3306:cacti' => $this->main, 'other:3306:cacti' => $handle])
		->and($GLOBALS['database_hostname'])->toBe('main')
		->and(array_column($GLOBALS['database_details'], 'database_hostname'))->toBe(['main'])
		->and(db_current_connection($this->other))->toBe($handle);
});

test('a lost connection opened as persistent is opened again as persistent', function () : void {
	$GLOBALS['database_details'][1]['database_persist'] = true;
	$handle                                             = $this->other;

	expect(db_check_reconnect($handle))->toBeTrue()
		->and($GLOBALS['db_check_reconnect_args'][0])->toHaveCount(14)
		->and($GLOBALS['db_check_reconnect_args'][0][13])->toBeTrue();
});

test('a persistent connection is still persistent after a failed reconnect', function () : void {
	$GLOBALS['database_details'][1]['database_persist'] = true;
	$GLOBALS['db_check_reconnect_new']                  = false;
	$handle                                             = $this->other;

	db_check_reconnect($handle);

	$GLOBALS['db_check_reconnect_new'] = connection(false);

	expect(db_check_reconnect($handle))->toBeTrue()
		->and($GLOBALS['db_check_reconnect_args'][1][13])->toBeTrue();
});

test('a second loss leads every older handle to the newest connection', function () : void {
	$first = $handle = $this->other;
	db_check_reconnect($handle);

	$second                            = $handle;
	$second->lost                      = true;
	$GLOBALS['db_check_reconnect_new'] = connection(false);

	$GLOBALS['database_details'][] = array_replace($GLOBALS['database_details'][0], ['database_conn' => $second, 'database_hostname' => 'other']);

	expect(db_check_reconnect($first))->toBeTrue()
		->and($first)->toBe($GLOBALS['db_check_reconnect_new'])
		->and(db_current_connection($this->other))->toBe($first)
		->and(db_current_connection($second))->toBe($first);
});

test('a failed reconnect is logged and keeps the details for the next try', function () : void {
	$GLOBALS['db_check_reconnect_new'] = false;
	$handle                            = $this->other;

	expect(db_check_reconnect($handle))->toBeFalse()
		->and($handle)->toBe($this->other)
		->and($GLOBALS['db_check_reconnect_log'])->toBe(['ERROR: The database connection was lost and could not be replaced, server other:3306/cacti'])
		->and($GLOBALS['database_sessions']['main:3306:cacti'])->toBe($this->main)
		->and(array_column($GLOBALS['database_details'], 'database_hostname'))->toBe(['main']);

	$GLOBALS['db_check_reconnect_new'] = connection(false);

	expect(db_check_reconnect($handle))->toBeTrue()
		->and($handle)->toBe($GLOBALS['db_check_reconnect_new'])
		->and($GLOBALS['db_check_reconnect_calls'])->toBe(['other/cacti', 'other/cacti']);
});

test('the default connection can be replaced after a failed reconnect', function () : void {
	$this->main->lost                  = true;
	$GLOBALS['db_check_reconnect_new'] = false;
	$default                           = false;

	expect(db_check_reconnect($default))->toBeFalse();

	$GLOBALS['db_check_reconnect_new'] = connection(false);

	expect(db_check_reconnect($default))->toBeTrue()
		->and(db_current_connection($this->main))->toBe($GLOBALS['db_check_reconnect_new'])
		->and($GLOBALS['database_sessions']['main:3306:cacti'])->toBe($GLOBALS['db_check_reconnect_new'])
		->and(array_column($GLOBALS['database_details'], 'database_hostname'))->toBe(['other']);
});

test('a lost connection from elsewhere is not replaced by the default one', function () : void {
	$handle = connection(true);

	expect(db_check_reconnect($handle))->toBeFalse()
		->and($GLOBALS['db_check_reconnect_calls'])->toBe([]);
});

test('an open connection is left alone', function () : void {
	$handle  = $this->main;
	$default = false;

	expect(db_check_reconnect($handle))->toBeTrue()
		->and(db_check_reconnect($default))->toBeTrue()
		->and($handle)->toBe($this->main)
		->and($default)->toBeFalse()
		->and($GLOBALS['db_check_reconnect_calls'])->toBe([]);
});
