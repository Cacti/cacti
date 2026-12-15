<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * An edit page opened with the id of a record that does not exist read the
 * name (and other columns) of an empty row, logging "Undefined array key"
 * warnings, and the graph rule page also ran a broken SQL query. Each page now
 * returns to its list with an error message, like vdef.php and sites.php.
 */

$root = dirname(__DIR__, 3);

dataset('edit_pages', array(
	'data template'      => array('data_templates.php', 'template_edit', '$template', 'data_template_not_found', '$template[\'name\']'),
	'device template'    => array('host_templates.php', 'template_edit', '$host_template', 'host_template_not_found', '$host_template[\'name\']'),
	'source profile'     => array('data_source_profiles.php', 'profile_edit', '$profile', 'profile_not_found', '$profile[\'name\']'),
	'snmp option set'    => array('automation_snmp.php', 'automation_snmp_edit', '$snmp_group', 'snmp_option_not_found', '$snmp_group[\'name\']'),
	'graph rule'         => array('automation_graph_rules.php', 'automation_graph_rules_edit', '$rule', 'rule_not_found', '$rule[\'graph_type_id\']'),
	'automation template' => array('automation_templates.php', 'template_edit', '$host_template', 'automation_template_not_found', '$host_template[\'host_template\']'),
	'data collector'     => array('pollers.php', 'poller_edit', '$poller', 'poller_not_found', '$poller[\'name\']'),
	'cdef'               => array('cdef.php', 'cdef_edit', '$cdef', 'cdef_not_found', '$cdef[\'name\']'),
	'notification receiver' => array('managers.php', 'manager_edit', '$manager', 'manager_not_found', '$manager[\'description\']'),
));

test('an edit page returns to its list when the record does not exist', function ($file, $function, $var, $key, $first_use) use ($root) {
	$source = file_get_contents($root . '/' . $file);

	preg_match('/\nfunction ' . $function . '\(.*?\n}\n/s', $source, $match);

	expect($match)->not->toBeEmpty();

	$body  = $match[0];
	$check = strpos($body, 'if (!cacti_sizeof(' . $var . ')) {');
	$use   = strpos($body, $first_use);

	expect($check)->not->toBeFalse()
		->and($use)->not->toBeFalse()
		->and($check)->toBeLessThan($use);

	$guard = substr($body, $check, 300);

	expect($guard)->toContain("raise_message('" . $key . "'")
		->and($guard)->toContain("cacti_header('" . $file . "');")
		->and($guard)->toContain('exit;');
})->with('edit_pages');

test('the CDEF editor returns to its list for a record that does not exist', function () {
	require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/FuzzedRequestProbe.php', array(json_encode(array('case' => 'cdef_edit', 'request' => array('id' => '99')))));

	expect($result['messages'])->toBe(array('cdef_not_found'))
		->and($result['headers'])->toBe(array('cacti_header: cdef.php'))
		->and($result['finished'])->toBeFalse()
		->and($result['warnings'])->toBe(array());
});

/*
 * A missing user group id opens the new group form instead (#9345, checked by
 * tests/e2e/users_groups_http.py), without reading the columns of the empty row.
 */
test('a missing user group opens the new group form without a redirect or warning', function () {
	require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

	$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/FuzzedRequestProbe.php', array(json_encode(array('case' => 'group_edit', 'request' => array('id' => '99', 'tab' => 'general')))));

	expect($result['messages'])->toBe(array())
		->and($result['headers'])->toBe(array())
		->and($result['finished'])->toBeTrue()
		->and($result['warnings'])->toBe(array())
		->and($result['output'])->toContain('User Group Management [new]');
});

test('a missing user group opened on a permission tab also opens the new group form', function () {
	require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

	foreach (array('permsg', 'permsd', 'permste', 'permstr', 'members') as $tab) {
		$result = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/FuzzedRequestProbe.php', array(json_encode(array('case' => 'group_edit', 'request' => array('id' => '99', 'tab' => $tab)))));

		expect($result['finished'])->toBeTrue($tab)
			->and($result['warnings'])->toBe(array())
			->and($result['output'])->toContain('User Group Management [new]')
			->and($result['output'])->not->toContain('tab=permsg');
	}
});
