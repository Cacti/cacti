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

/*
 * Tree Rules associated with a Device Template were saved but never run. They
 * run now, so the 1.3.0 upgrade logs how many such associations there are:
 * the Devices of those templates may land in other trees than before.
 */

namespace Upgrade130TreeRuleAssociationsTest;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

/**
 * Returns the connection key db_execute_prepared() looks up by default.
 */
function upgrade_tree_rule_connection_key() : string {
	global $database_default, $database_hostname, $database_port;

	return "$database_hostname:$database_port:$database_default";
}

beforeEach(function () {
	$this->conn = new \FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE automation_templates_rules (id INTEGER PRIMARY KEY, template_id INTEGER, rule_type INTEGER, rule_id INTEGER)');

	// cacti_log() writes the upgrade's NOTE line to this file
	$this->log             = tempnam(sys_get_temp_dir(), 'cacti-tree-rule-upgrade-log');
	$this->previous        = $GLOBALS['database_sessions'] ?? null;
	$this->previousOptions = $GLOBALS['config'][OPTIONS_CLI] ?? null;

	$GLOBALS['config'][OPTIONS_CLI] = ['log_destination' => 1, 'log_verbosity' => 2, 'path_cactilog' => $this->log] + ($this->previousOptions ?? []);

	$GLOBALS['database_sessions'][upgrade_tree_rule_connection_key()] = $this->conn;
});

afterEach(function () {
	if ($this->previous === null) {
		unset($GLOBALS['database_sessions']);
	} else {
		$GLOBALS['database_sessions'] = $this->previous;
	}

	if ($this->previousOptions === null) {
		unset($GLOBALS['config'][OPTIONS_CLI]);
	} else {
		$GLOBALS['config'][OPTIONS_CLI] = $this->previousOptions;
	}

	if (is_file($this->log)) {
		unlink($this->log);
	}
});

test('the upgrade logs the tree rule associations that now apply', function () {
	// two tree rules on template 1, one on template 2, and a graph rule
	$this->conn->exec('INSERT INTO automation_templates_rules (template_id, rule_type, rule_id) VALUES (1, 2, 5), (1, 2, 6), (2, 2, 5), (1, 1, 7)');

	ob_start();
	upgrade_tree_rule_associations_1_3_0();
	ob_end_clean();

	expect((string) file_get_contents($this->log))->toContain('NOTE: 3 Tree Rule associations of 2 Device Templates, ignored before, now apply. Devices of these templates may be placed in other Trees than before.');
});

test('the upgrade logs nothing without tree rule associations', function () {
	$this->conn->exec('INSERT INTO automation_templates_rules (template_id, rule_type, rule_id) VALUES (1, 1, 7)');

	ob_start();
	upgrade_tree_rule_associations_1_3_0();
	ob_end_clean();

	expect((string) file_get_contents($this->log))->not->toContain('Tree Rule associations');
});

test('the note is written after the template rules table exists', function () {
	$source = file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php');

	$table = strpos($source, "db_install_update_table('automation_templates_rules', \$data);");
	$note  = strpos($source, "\tupgrade_tree_rule_associations_1_3_0();");

	expect($table)->not->toBeFalse()
		->and($note)->not->toBeFalse()
		->and($note)->toBeGreaterThan($table);
});
