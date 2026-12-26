<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

beforeEach(function () {
	$this->schema  = file_get_contents(CACTI_PATH_BASE . '/cacti.sql');
	$this->upgrade = file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php');
	$this->audit   = file_get_contents(CACTI_PATH_BASE . '/docs/audit_schema.sql');
});

test('the fresh install schema indexes the session invalidation and garbage collection columns', function () {
	expect($this->schema)->toMatch('/CREATE TABLE `sessions` \(.*?KEY `user_id` \(`user_id`\).*?KEY `access` \(`access`\).*?\) ENGINE=/s');
});

test('the fresh install schema indexes host template filtering', function () {
	expect($this->schema)->toMatch('/CREATE TABLE `host` \(.*?KEY host_template_id \(host_template_id\).*?\) ENGINE=/s');
});

test('the upgrade adds the session indexes idempotently through the installer helpers', function () {
	expect($this->upgrade)->toContain(
		"db_install_add_key('sessions', 'INDEX', 'user_id', ['user_id']);",
		"db_install_add_key('sessions', 'INDEX', 'access', ['access']);",
		"db_install_add_key('host', 'INDEX', 'host_template_id', ['host_template_id']);"
	);
});

// audit_database.php compares each column's Key attribute; indexing a column
// flips it to MUL, so the audit_schema.sql table_columns rows must record it
// or the schema audit fails on host and sessions.
test('the audit schema marks the indexed columns as keyed', function () {
	expect($this->audit)->toContain(
		"INSERT INTO `table_columns` VALUES ('host',4,'host_template_id','mediumint(8) unsigned','NO','MUL','0','');",
		"INSERT INTO `table_columns` VALUES ('sessions',3,'access','int(10) unsigned','YES','MUL',NULL,'');",
		"INSERT INTO `table_columns` VALUES ('sessions',5,'user_id','int(10) unsigned','NO','MUL','0','');"
	);
});

test('the audit schema records the new indexes', function () {
	expect($this->audit)->toContain(
		"INSERT INTO `table_indexes` VALUES ('host',1,'host_template_id',1,'host_template_id','A',1,NULL,NULL,'','BTREE','');",
		"INSERT INTO `table_indexes` VALUES ('sessions',1,'user_id',1,'user_id','A',0,NULL,NULL,'','BTREE','');",
		"INSERT INTO `table_indexes` VALUES ('sessions',1,'access',1,'access','A',0,NULL,NULL,'YES','BTREE','');"
	);
});
