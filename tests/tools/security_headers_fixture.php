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

/* Database fixture for check_security_headers.sh. Run only against a
 * disposable test database.
 *
 *   setup <state-file>     read a temporary admin password from STDIN, save
 *                          what the harness changes, enable remember-me and
 *                          add an empty graph; prints the local_graph_id
 *   set <name> <value>     store a setting
 *   teardown <state-file>  restore everything setup saved */

chdir(__DIR__ . '/../..');
require('./include/cli_check.php');

$fixture_settings = array('content_security_policy_script', 'content_security_alternate_sources', 'auth_cache_enabled');

function fixture_set_setting($name, $value) {
	if ($value === null) {
		db_execute_prepared('DELETE FROM settings WHERE name = ?', array($name));
	} else {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array($name, $value));
	}
}

$fixture_action = isset($argv[1]) ? $argv[1] : '';

switch ($fixture_action) {
	case 'setup':
		$fixture_password = trim((string) stream_get_contents(STDIN));

		if ($fixture_password === '' || !isset($argv[2])) {
			fwrite(STDERR, "usage: setup <state-file> < password\n");
			exit(1);
		}

		$fixture_state = array(
			'admin'    => db_fetch_row('SELECT password, must_change_password, password_change, enabled FROM user_auth WHERE id = 1'),
			'settings' => array(),
			'cache_id' => (int) db_fetch_cell('SELECT COALESCE(MAX(id), 0) FROM user_auth_cache'),
		);

		foreach ($fixture_settings as $name) {
			$row = db_fetch_row_prepared('SELECT value FROM settings WHERE name = ?', array($name));
			$fixture_state['settings'][$name] = cacti_sizeof($row) ? $row['value'] : null;
		}

		/* Save the state before changing anything so teardown can restore it. */
		$fixture_state['graph_id'] = 0;
		file_put_contents($argv[2], json_encode($fixture_state));

		db_execute_prepared("UPDATE user_auth SET password = ?, must_change_password = '', password_change = '', enabled = 'on' WHERE id = 1",
			array(password_hash($fixture_password, PASSWORD_DEFAULT)));

		fixture_set_setting('auth_cache_enabled', 'on');
		fixture_set_setting('content_security_policy_script', '');
		fixture_set_setting('content_security_alternate_sources', '');

		db_execute("INSERT INTO graph_local (host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (0, 0, 0, '')");
		$fixture_state['graph_id'] = (int) db_fetch_insert_id();

		$fixture_graph = db_execute_prepared("INSERT INTO graph_templates_graph
			(local_graph_template_graph_id, local_graph_id, graph_template_id, title, title_cache, height, width, image_format_id, upper_limit, lower_limit, vertical_label, auto_scale, auto_scale_opts, auto_padding, base_value)
			VALUES (0, ?, 0, 'security headers', 'security headers', 120, 400, 1, '100', '0', '', 'on', 2, 'on', 1000)",
			array($fixture_state['graph_id']));

		/* Record the new graph so teardown removes it. */
		file_put_contents($argv[2], json_encode($fixture_state));

		if (!$fixture_graph || !$fixture_state['graph_id']) {
			fwrite(STDERR, "could not create the graph fixture\n");
			exit(1);
		}

		print $fixture_state['graph_id'] . PHP_EOL;

		break;
	case 'set':
		if (!isset($argv[3]) || !in_array($argv[2], $fixture_settings, true)) {
			fwrite(STDERR, "usage: set <name> <value>\n");
			exit(1);
		}

		fixture_set_setting($argv[2], $argv[3]);

		break;
	case 'teardown':
		$fixture_state = isset($argv[2]) && is_readable($argv[2]) ? json_decode(file_get_contents($argv[2]), true) : null;

		if (!is_array($fixture_state)) {
			fwrite(STDERR, "missing state file\n");
			exit(1);
		}

		if (cacti_sizeof($fixture_state['admin'])) {
			db_execute_prepared('UPDATE user_auth SET password = ?, must_change_password = ?, password_change = ?, enabled = ? WHERE id = 1',
				array($fixture_state['admin']['password'], $fixture_state['admin']['must_change_password'], $fixture_state['admin']['password_change'], $fixture_state['admin']['enabled']));
		}

		foreach ($fixture_state['settings'] as $name => $value) {
			fixture_set_setting($name, $value);
		}

		db_execute_prepared('DELETE FROM user_auth_cache WHERE id > ?', array($fixture_state['cache_id']));
		db_execute_prepared('DELETE FROM graph_templates_graph WHERE local_graph_id = ?', array($fixture_state['graph_id']));
		db_execute_prepared('DELETE FROM graph_local WHERE id = ?', array($fixture_state['graph_id']));

		break;
	default:
		fwrite(STDERR, "usage: security_headers_fixture.php setup|set|teardown ...\n");
		exit(1);
}
