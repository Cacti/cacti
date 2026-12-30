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
*/

/*
 * Imports the Redis / Valkey template source with import_xml_data() and reads
 * back what a user is asked for when adding a graph.
 *
 * CACTI_PROCESS_TEST_DSN (falling back to CACTI_TEST_MYSQL_DSN) names a
 * disposable server; the account needs CREATE DATABASE, and the test creates
 * and drops its own database.  Skips if no server is reachable.
 */

require_once dirname(__DIR__) . '/Unit/Core/Templates/TemplateExchangeFixture.php';
require_once dirname(__DIR__, 2) . '/lib/import.php';
require_once dirname(__DIR__, 2) . '/lib/xml.php';
require_once dirname(__DIR__, 2) . '/lib/utility.php';

beforeEach(function () {
	$dsn = getenv('CACTI_PROCESS_TEST_DSN') ?: (getenv('CACTI_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=33061');

	$this->db = null;

	try {
		$this->db = new PDO($dsn, getenv('CACTI_TEST_MYSQL_USER') ?: 'root', getenv('CACTI_TEST_MYSQL_PASS') ?: 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
	} catch (PDOException $e) {
		test()->markTestSkipped('No MySQL/MariaDB test instance reachable at ' . $dsn . ': ' . $e->getMessage());
	}

	$this->database = 'cacti_redis_template_' . getmypid();
	$this->db->exec("DROP DATABASE IF EXISTS `$this->database`");
	$this->db->exec("CREATE DATABASE `$this->database`");
	$this->db->exec("USE `$this->database`");

	// the mode db_connect_real() leaves on a Cacti connection
	$this->db->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES,NO_ENGINE_SUBSTITUTION'");

	$schema = $this->db->query((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql'));

	// read every result, so that a failed statement in the schema is reported here
	while ($schema->nextRowset()) {
		continue;
	}
	$schema->closeCursor();

	// the default comes from the settings page, which this test does not load
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('default_test_source', '')");

	$this->import_globals = template_exchange_wire($this->db, ['preview_only', 'import_messages', 'import_debug_info', 'ignorable_hashes']);

	$GLOBALS['preview_only']      = false;
	$GLOBALS['import_messages']   = [];
	$GLOBALS['import_debug_info'] = [];
});

afterEach(function () {
	if (isset($this->import_globals)) {
		template_exchange_restore($this->import_globals);
	}

	if ($this->db !== null) {
		$this->db->exec("DROP DATABASE IF EXISTS `$this->database`");
	}
});

test('importing the Redis template keeps every connection field, counter type and colour', function () {
	$profile = (int) $this->db->query('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1')->fetchColumn();
	$xml     = (string) file_get_contents(dirname(__DIR__, 2) . '/install/templates/source/Redis_Valkey.xml');
	$result  = import_xml_data($xml, false, $profile);

	expect($result)->toBeArray();

	$fields = $this->db->query("SELECT dt.name, GROUP_CONCAT(dif.data_name ORDER BY dif.data_name) AS fields
		FROM data_template AS dt
		INNER JOIN data_input_data AS did
		ON did.data_template_id = dt.id
		INNER JOIN data_input_fields AS dif
		ON dif.id = did.data_input_field_id
		WHERE dt.name LIKE 'Redis/Valkey - %'
		AND did.local_data_id = 0
		AND did.t_value = 'on'
		GROUP BY dt.name")->fetchAll(PDO::FETCH_KEY_PAIR);

	expect($fields)->toHaveCount(6)
		->and(array_values(array_unique($fields)))->toBe(['host,password,port,socket,tls,username']);

	$types = $this->db->query("SELECT data_source_name, data_source_type_id
		FROM data_template_rrd
		WHERE local_data_id = 0
		AND data_source_name IN ('used_cpu_sys', 'used_cpu_user', 'total_net_in')")->fetchAll(PDO::FETCH_KEY_PAIR);

	ksort($types);

	expect(array_map(intval(...), $types))->toBe(['total_net_in' => 3, 'used_cpu_sys' => 7, 'used_cpu_user' => 7]);

	$uncoloured = $this->db->query("SELECT COUNT(*)
		FROM graph_templates_item AS gti
		INNER JOIN graph_templates AS gt
		ON gt.id = gti.graph_template_id
		LEFT JOIN colors AS c
		ON c.id = gti.color_id
		WHERE gt.name LIKE 'Redis/Valkey - %'
		AND gti.graph_type_id IN (4, 5, 6, 7, 8)
		AND c.id IS NULL")->fetchColumn();

	expect((int) $uncoloured)->toBe(0);
});
