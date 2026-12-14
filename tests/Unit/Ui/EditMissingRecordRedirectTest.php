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

/*
 * A missing user group id opens the new group form instead (#9345, checked by
 * tests/e2e/users_groups_http.py), so group_edit() must not redirect and must
 * read the empty row only behind a cacti_sizeof() check.
 */
test('a missing user group opens the new group form without reading the empty row', function () use ($root) {
	preg_match('/\nfunction group_edit\(.*?\n}\n/s', file_get_contents($root . '/user_group_admin.php'), $match);

	expect($match)->not->toBeEmpty();

	$body = $match[0];

	expect($body)->not->toContain('group_not_found')
		->and($body)->not->toContain('cacti_header(')
		->and($body)->toContain("\$header_label = cacti_sizeof(\$group) ? __esc('User Group Management [edit: %s]', \$group['name']) : __('User Group Management [new]');");

	preg_match_all('/[^\n]*\$group\[\'[^\n]*/', $body, $reads);

	expect($reads[0])->not->toBeEmpty();

	foreach ($reads[0] as $read) {
		expect($read)->toContain('cacti_sizeof($group) ?');
	}
});
