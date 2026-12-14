<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A form that fails keeps what was entered and marks the field in error.
 * The Data Collector form refuses zero processes or threads, and a Network
 * Discovery range refuses a ping port that does not exist.
 */

namespace CactiFormErrorRetentionTest;

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);
cacti_fixture_source_function($root . '/lib/functions.php', 'form_input_validate', __NAMESPACE__);
cacti_fixture_source_function($root . '/automation_networks.php', 'api_networks_save', __NAMESPACE__);
cacti_fixture_source_function($root . '/pollers.php', 'form_save', __NAMESPACE__);

const MESSAGE_LEVEL_WARN  = 2;
const MESSAGE_LEVEL_ERROR = 3;

function read_config_option($name) {
	return '';
}

function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['fer_messages'][] = $id;
}

function is_error_message() {
	return !empty($_SESSION['sess_error_fields']) || in_array('automation_message', $GLOBALS['fer_messages'], true);
}

function sql_save($save, $table) {
	$GLOBALS['fer_saved'][$table] = $save;

	return 5;
}

function __esc($text, ...$args) {
	return vsprintf($text, $args);
}

function __($text, ...$args) {
	return vsprintf($text, $args);
}

function automation_calculate_total_ips($range) {
	return preg_match('/^192\.0\.2\.0\/30$/', $range) ? 2 : false;
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function csrf_require_post() {
}

function isset_request_var($name) {
	return isset($GLOBALS['fer_request'][$name]);
}

function get_filter_request_var($name) {
	return $GLOBALS['fer_request'][$name];
}

function get_nfilter_request_var($name) {
	return $GLOBALS['fer_request'][$name] ?? '';
}

function is_ipaddress($value) {
	return true;
}

function is_realm_allowed($realm) {
	return true;
}

function poller_check_duplicate_poller_id($id, $hostname, $column) {
	return false;
}

function header($location) {
	$GLOBALS['fer_location'] = $location;
}

function network(array $changes = array()) : array {
	return $changes + array(
		'id' => '2', 'name' => 'net', 'poller_id' => '1', 'site_id' => '1', 'subnet_range' => '192.0.2.0/30',
		'dns_servers' => 'dns.example.com', 'threads' => '1', 'run_limit' => '1200', 'notification_email' => '',
		'notification_fromname' => '', 'notification_fromemail' => '', 'snmp_id' => '1', 'ping_method' => '2',
		'ping_port' => '23', 'ping_timeout' => '400', 'ping_retries' => '1', 'sched_type' => '1',
		'start_at' => '2026-12-14 08:00', 'orig_start_at' => '2026-12-14 08:00',
		'orig_sched_type' => '1', 'recur_every' => '1'
	);
}

function save_poller(string $processes, string $threads) : void {
	$GLOBALS['fer_request'] = array(
		'save_component_poller' => '1', 'id' => '1', 'name' => 'Main Poller', 'hostname' => '192.0.2.1',
		'timezone' => 'UTC', 'notes' => '', 'processes' => $processes, 'threads' => $threads
	);

	form_save();
}

beforeEach(function () {
	$_SESSION                 = array();
	$GLOBALS['fer_messages']  = array();
	$GLOBALS['fer_saved']     = array();
});

test('an invalid range marks the subnet field, so the other values stay on the form', function () {
	expect(api_networks_save(network(array('subnet_range' => '300.1.1.0/24', 'dns_servers' => 'kept.example.com'))))->toBeNull();

	expect($_SESSION['sess_error_fields'])->toBe(array('subnet_range' => 'subnet_range'));
	expect($_SESSION['sess_field_values']['dns_servers'])->toBe('kept.example.com');
	expect($GLOBALS['fer_saved'])->toBe(array());
});

test('a ping port above 65535 is refused and a valid one is saved', function () {
	api_networks_save(network(array('ping_port' => '99999')));

	expect($_SESSION['sess_error_fields'])->toBe(array('ping_port' => 'ping_port'));
	expect($GLOBALS['fer_saved'])->toBe(array());

	$_SESSION = array();
	$GLOBALS['fer_messages'] = array();

	expect(api_networks_save(network(array('ping_port' => '65535'))))->toBe(5);
	expect($GLOBALS['fer_saved']['automation_networks']['ping_port'])->toBe('65535');
});

test('a Data Collector needs at least one process and one thread', function () {
	save_poller('0', '4');
	expect($_SESSION['sess_error_fields'])->toBe(array('processes' => 'processes'));

	$_SESSION = array();
	save_poller('2', '0');
	expect($_SESSION['sess_error_fields'])->toBe(array('threads' => 'threads'));
	expect($GLOBALS['fer_saved'])->toBe(array());

	$_SESSION = array();
	save_poller('2', '10');
	expect($_SESSION['sess_error_fields'] ?? array())->toBe(array());
	expect($GLOBALS['fer_saved']['poller']['processes'])->toBe('2');
	expect($GLOBALS['fer_saved']['poller']['threads'])->toBe('10');
});

test('the External Link form keeps the entered URL when another field fails', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/links.php');
	$keep   = strpos($source, "\$_SESSION['sess_field_values']['fileurl'] = \$fileurl;");
	$check  = strpos($source, "if (preg_match('/^(ht|f)tps?:");

	expect($keep)->not->toBeFalse();
	expect($keep)->toBeLessThan($check);
});

test('the Mail tab keeps the Sendmail path while another mail service is used', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/settings.php');
	$start  = strpos($source, 'function initMail()');
	$mail   = substr($source, $start, strpos($source, 'function initBoostCache()') - $start);

	expect($source)->toContain("!(\$field_name == 'settings_sendmail_path' && get_nfilter_request_var('settings_how') != '1') &&");
	expect($mail)->not->toContain("\$('#settings_sendmail_path').val('');");
});
