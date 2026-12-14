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
 *
 * tests/fixtures/Core/FormErrorRetentionProbe.php runs the unchanged save functions
 * of automation_networks.php and pollers.php.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function form_error_save_network(array $changes) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/FormErrorRetentionProbe.php', array(json_encode(array('mode' => 'network', 'changes' => $changes))));
}

function form_error_save_poller(string $processes, string $threads) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/FormErrorRetentionProbe.php', array(json_encode(array('mode' => 'poller', 'processes' => $processes, 'threads' => $threads))));
}

test('an invalid range marks the subnet field, so the other values stay on the form', function () {
	$save = form_error_save_network(array('subnet_range' => '300.1.1.0/24', 'dns_servers' => 'kept.example.com'));

	expect($save['result'])->toBeNull();
	expect($save['session']['sess_error_fields'])->toBe(array('subnet_range' => 'subnet_range'));
	expect($save['session']['sess_field_values']['dns_servers'])->toBe('kept.example.com');
	expect($save['saved'])->toBe(array());
});

test('a field posted as an array is refused instead of being saved', function () {
	$save = form_error_save_network(array('name' => array('x', 'y')));

	expect($save['session']['sess_error_fields'])->toBe(array('name' => 'name'));
	expect($save['session']['sess_field_values']['name'])->toBe('');
	expect($save['saved'])->toBe(array());
});

test('a ping port above 65535 is refused and a valid one is saved', function () {
	$save = form_error_save_network(array('ping_port' => '99999'));

	expect($save['session']['sess_error_fields'])->toBe(array('ping_port' => 'ping_port'));
	expect($save['saved'])->toBe(array());

	$save = form_error_save_network(array('ping_port' => '65535'));

	expect($save['result'])->toBe(5);
	expect($save['saved']['automation_networks']['ping_port'])->toBe('65535');
});

test('a Data Collector needs at least one process and one thread', function () {
	expect(form_error_save_poller('0', '4')['session']['sess_error_fields'])->toBe(array('processes' => 'processes'));

	$save = form_error_save_poller('2', '0');
	expect($save['session']['sess_error_fields'])->toBe(array('threads' => 'threads'));
	expect($save['saved'])->toBe(array());

	$save = form_error_save_poller('2', '10');
	expect($save['session']['sess_error_fields'] ?? array())->toBe(array());
	expect($save['saved']['poller']['processes'])->toBe('2');
	expect($save['saved']['poller']['threads'])->toBe('10');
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
