<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * ext-snmp raises TypeError and ValueError, which are not Exceptions, for
 * arguments it rejects. A session call that fails that way is a failed call
 * (an empty array), as it is for an SNMPException.
 */

if (!defined('SNMP_POLLER')) {
	define('SNMP_POLLER', 'SNMP');
}

(function () {
	global $config;

	$root = dirname(__DIR__, 4);

	$config['php_snmp_support'] = true;
	$config['include_path']     = $root . '/include';
	$config['base_path']        = $root;

	require_once $root . '/lib/snmp.php';
})();

/* lib/snmp.php declares the native session only when ext-snmp support was on at its first include, which an
 * earlier test in a combined run may have decided otherwise */
if (class_exists('SNMP') && !class_exists('CactiSnmpNativeSession')) {
	class CactiSnmpNativeSession extends \SNMP {
		public $bulk_walk_size;
		public $value_output_format;
	}
}

function snmp_session_errors_setup() {
	global $config;

	$config['is_web']               = false;
	$config['config_options_array'] = array(
		'log_verbosity'   => POLLER_VERBOSITY_NONE,
		'path_cactilog'   => sys_get_temp_dir() . '/cacti-snmp-session-errors-' . getmypid() . '.log',
		'log_destination' => 1,
	);

	/* the extension warns that nothing answered */
	set_error_handler(static fn () => true, E_WARNING);
}

afterEach(function () {
	restore_error_handler();
});

test('a walk with a non-numeric max repetitions is a failed walk, not a TypeError', function () {
	snmp_session_errors_setup();

	$session = new CactiSnmpNativeSession(\SNMP::VERSION_2c, '127.0.0.1:1', 'public', 100000, 0);

	expect(cacti_snmp_session_walk($session, '.1.3.6.1.2.1.1', false, 'abc', 0))->toBe(array());
})->skip(!class_exists('CactiSnmpNativeSession'), 'ext-snmp is not loaded');

test('a get or getnext that the extension rejects with a ValueError is a failed call (false)', function (string $function, string $method) {
	snmp_session_errors_setup();

	$session = new class(\SNMP::VERSION_2c, '127.0.0.1:1', 'public', 100000, 0) extends CactiSnmpNativeSession {
		public function get($objectId, $preserveKeys = false) : mixed {
			throw new \ValueError('Security level must be one of "noAuthNoPriv", "authNoPriv", or "authPriv"');
		}

		public function getnext($objectId) : mixed {
			throw new \ValueError('Array of object IDs cannot be empty');
		}
	};

	expect($function($session, '.1.3.6.1.2.1.1.1.0'))->toBeFalse();
})->with(array(
	'get'     => array('cacti_snmp_session_get', 'get'),
	'getnext' => array('cacti_snmp_session_getnext', 'getnext'),
))->skip(!class_exists('CactiSnmpNativeSession'), 'ext-snmp is not loaded');
