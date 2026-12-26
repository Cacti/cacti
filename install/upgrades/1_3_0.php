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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

function upgrade_to_1_3_0() : void {
	upgrade_aggregate_item_overrides();
	db_install_execute("CREATE TABLE IF NOT EXISTS process_locks (
		key_id varchar(64) NOT NULL,
		key_token varchar(44) NOT NULL,
		key_expiration int(10) unsigned NOT NULL,
		PRIMARY KEY (key_id)
	) ENGINE=InnoDB COMMENT='Serializes Cacti Process Registry Mutations'");

	db_install_execute("CREATE TABLE IF NOT EXISTS user_layouts (
		id int(10) unsigned NOT NULL auto_increment,
		user_id int(10) unsigned NOT NULL default '0',
		page varchar(64) NOT NULL default '',
		name varchar(128) NOT NULL default '',
		data text NOT NULL,
		PRIMARY KEY (id),
		KEY user_id (user_id),
		KEY page (page)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Stores user defined and published filter layouts'");

	// Opaque OpenID Connect issuer and subject values compare byte for byte,
	// so they are binary rather than case-insensitive text.
	db_install_execute("CREATE TABLE IF NOT EXISTS user_auth_identity (
		provider_id int(10) unsigned NOT NULL,
		issuer varbinary(255) NOT NULL,
		subject varbinary(255) NOT NULL,
		user_id int(10) unsigned NOT NULL,
		created timestamp NOT NULL default current_timestamp,
		PRIMARY KEY (provider_id, issuer, subject),
		UNIQUE KEY provider_user (provider_id, issuer, user_id),
		KEY user_id (user_id)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Links OpenID Connect issuer and subject pairs to user accounts'");

	// The exact accounts Link Accounts Created Before Identity Linking may
	// link. Recording ids, not a highest id, keeps an account that reuses a
	// deleted id out, as MySQL before 8.0 and older MariaDB can after a restart.
	db_install_execute("CREATE TABLE IF NOT EXISTS user_auth_identity_legacy (
		provider_id int(10) unsigned NOT NULL,
		user_id int(10) unsigned NOT NULL,
		PRIMARY KEY (provider_id, user_id),
		KEY user_id (user_id)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Accounts an OpenID Connect provider may link automatically by username'");

	// OpenID Connect providers exist only on develop installs, whose
	// login_providers table is already in place; an upgrade from 1.2.x has no
	// such provider for login_providers_convert_1_3_0() to bring in.
	upgrade_oidc_link_legacy_1_3_0();

	upgrade_rate_limiter_state_table();

	db_install_change_column('version', ['name' => 'cacti', 'type' => 'char(30)', 'NULL' => false, 'default' => '']);

	db_install_add_column('user_auth', ['name' => 'tfa_enabled', 'type' => 'char(3)', 'NULL' => false, 'default' => '']);
	db_install_add_column('user_auth', ['name' => 'tfa_secret', 'type' => 'char(50)', 'NULL' => false, 'default' => '']);

	// JSON map of login_providers.id => IDP group name used for automatic
	// User Group assignment at login time.
	db_install_add_column('user_auth_group', ['name' => 'auto_assignments', 'type' => 'longtext', 'NULL' => true, 'after' => 'enabled']);

	db_install_add_column('poller', ['name' => 'log_level', 'type' => 'int', 'NULL' => false, 'default' => '-1', 'after' => 'status']);
	db_install_add_column('poller', ['name' => 'dbsslkey', 'type' => 'varchar(255)', 'after' => 'dbssl']);
	db_install_add_column('poller', ['name' => 'dbsslcert', 'type' => 'varchar(255)', 'after' => 'dbsslkey']);
	db_install_add_column('poller', ['name' => 'dbsslca', 'type' => 'varchar(255)', 'after' => 'dbsslcert']);
	db_install_add_column('poller', ['name' => 'dbsslcapath', 'type' => 'varchar(255)', 'after' => 'dbsslca']);
	db_install_add_column('poller', ['name' => 'dbsslverifyservercert', 'type' => 'char(3)', 'after' => 'dbsslcapath', 'default' => 'on']);

	db_install_add_column('host', ['name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP']);
	db_install_add_column('host', ['name' => 'snmp_options', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'external_id']);
	db_install_add_column('host', ['name' => 'status_options_date', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00', 'after' => 'status_rec_date']);
	db_install_add_column('host', ['name' => 'snmp_retries', 'type' => 'tinyint(3) unsigned', 'NULL' => false, 'default' => '3', 'after' => 'snmp_timeout']);
	db_install_add_column('host', ['name' => 'current_errors', 'type' => 'int(10)', 'unsigned' => true, 'default' => '0', 'after' => 'polling_time']);

	// how a Device's Stream data combines with its own availability check, and whether, as of when, that data arrives
	db_install_add_column('host', ['name' => 'stream_availability', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'availability_method']);
	db_install_add_column('host', ['name' => 'stream_state', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_availability']);
	db_install_add_column('host', ['name' => 'stream_state_time', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_state']);

	db_install_add_key('host', 'INDEX', 'current_errors', ['current_errors']);

	db_install_add_column('poller_item', ['name' => 'snmp_retries', 'type' => 'tinyint(3) unsigned', 'NULL' => false, 'default' => '3', 'after' => 'snmp_timeout']);

	db_install_execute('UPDATE host SET snmp_retries = ?', [read_config_option('snmp_retries')]);
	db_install_execute('UPDATE poller_item SET snmp_retries = ?', [read_config_option('snmp_retries')]);

	db_install_add_column('graph_templates_item', ['name' => 'legend', 'type' => 'varchar(30)', 'default' => '', 'after' => 'text_format']);
	db_install_add_column('graph_templates_item', ['name' => 'color2_id', 'type' => 'mediumint(8)', 'unsigned' => true, 'default' => '0', 'after' => 'alpha']);
	db_install_add_column('graph_templates_item', ['name' => 'alpha2', 'type' => 'char(2)', 'default' => 'FF', 'after' => 'color2_id']);
	db_install_add_column('graph_templates_item', ['name' => 'gradheight', 'type' => 'tinyint(4)', 'default' => '50', 'after' => 'alpha2']);

	db_install_add_column('sites', ['name' => 'disabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'name']);
	db_install_add_column('sites', ['name' => 'region', 'type' => 'varchar(30)', 'NULL' => false, 'default' => '', 'after' => 'country']);

	// Completed provider migrations have already removed this legacy table.
	if (db_table_exists('user_domains_ldap')) {
		db_install_add_column('user_domains_ldap', ['name' => 'tls_certificate', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '3']);
	}

	foreach (['graph_templates_graph', 'aggregate_graph_templates_graph'] as $table) {
		foreach (['vertical_label_angle' => 3, 'right_axis_label_angle' => 3, 'right_axis_range' => 64] as $field => $length) {
			db_install_add_column($table, ['name' => 't_' . $field, 'type' => 'char(2)', 'default' => '']);
			db_install_add_column($table, ['name' => $field, 'type' => 'varchar(' . $length . ')', 'NULL' => false, 'default' => '']);
		}
	}

	db_install_add_column('graph_templates_graph', ['name' => 't_left_axis_format', 'type' => 'char(2)',  'default' => '', 'after' => 'right_axis_formatter']);
	db_install_add_column('graph_templates_graph', ['name' => 'left_axis_format', 'type' => 'mediumint(8)', 'NULL' => true, 'after' => 't_left_axis_format']);

	db_install_add_column('graph_templates', ['name' => 'class', 'type' => 'char(40)', 'default' => '', 'NULL' => true, 'after' => 'name']);
	db_install_add_column('graph_templates', ['name' => 'version', 'type' => 'char(10)', 'default' => '', 'NULL' => true, 'after' => 'class']);

	db_install_add_column('aggregate_graph_templates_graph', ['name' => 't_left_axis_format', 'type' => 'char(2)',  'default' => '0', 'after' => 'right_axis_formatter']);
	db_install_add_column('aggregate_graph_templates_graph', ['name' => 'left_axis_format', 'type' => 'mediumint(8)', 'NULL' => true, 'after' => 't_left_axis_format']);

	db_install_add_column('plugin_config', ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP', 'after' => 'version']);

	db_install_execute('UPDATE plugin_config SET last_updated = NOW() WHERE status IN (1,2,3,4) AND (last_updated IS NULL OR last_updated = "0000-00-00")');

	db_install_execute("UPDATE graph_templates SET class='unspecified' WHERE class = ''");
	db_install_execute("UPDATE graph_templates SET version = '" . CACTI_VERSION . "' WHERE version = ''");

	db_install_add_column('data_input_data', ['name' => 'data_template_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'data_template_data_id']);
	db_install_add_column('data_input_data', ['name' => 'local_data_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'data_template_id']);
	db_install_add_column('data_input_data', ['name' => 'host_id', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'local_data_id']);

	db_install_add_column('graph_templates', ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP']);
	db_install_add_column('data_template', ['name' => 'templates', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0']);
	db_install_add_column('data_template', ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP']);
	db_install_add_column('snmp_query', ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP']);

	db_install_add_key('data_input_data', 'INDEX', 'data_template_id', ['data_template_id']);
	db_install_add_key('data_input_data', 'INDEX', 'local_data_id', ['local_data_id']);
	db_install_add_key('data_input_data', 'INDEX', 'host_id', ['host_id']);

	db_install_add_key('poller_output_boost', 'INDEX', 'time', ['time']);
	db_install_add_key('host', 'INDEX', 'host_template_id', ['host_template_id']);
	db_install_add_key('sessions', 'INDEX', 'user_id', ['user_id']);
	db_install_add_key('sessions', 'INDEX', 'access', ['access']);

	upgrade_rrdcheck_user_log_keys();

	// automation_ips is a MEMORY table, where a HASH index on these mostly
	// equal values degrades to a scan; BTREE keeps each worker claim O(log n)
	db_install_add_key('automation_ips', 'INDEX', 'network_status_pid', ['network_id', 'status', 'pid'], 'BTREE');

	upgrade_boost_process_table();
	upgrade_aggregate_automation_schema();
	upgrade_http_data_input();

	upgrade_processes_table();

	// poller_output_boost_local_data_ids is a MEMORY table; its indexes default
	// to HASH unless USING BTREE is specified. Range/ORDER BY access against
	// local_data_id (boost_output_rrd_data(), boost_process_local_data_ids())
	// can't use a HASH index, forcing a filesort on every boost worker pass.
	// db_install_add_key() only compares index columns, not algorithm, so an
	// existing HASH index with matching columns would be skipped; check
	// INDEX_TYPE directly and rebuild only when it isn't already BTREE.
	if (db_table_exists('poller_output_boost_local_data_ids')) {
		$index_type = db_fetch_cell("SELECT INDEX_TYPE
			FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = SCHEMA()
			AND TABLE_NAME = 'poller_output_boost_local_data_ids'
			AND INDEX_NAME = 'PRIMARY'
			LIMIT 1");

		if ($index_type != '' && $index_type != 'BTREE') {
			db_install_execute('ALTER TABLE poller_output_boost_local_data_ids
				DROP PRIMARY KEY,
				ADD PRIMARY KEY USING BTREE (local_data_id)');
		}

		$index_type = db_fetch_cell("SELECT INDEX_TYPE
			FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = SCHEMA()
			AND TABLE_NAME = 'poller_output_boost_local_data_ids'
			AND INDEX_NAME = 'process_handler'
			LIMIT 1");

		if ($index_type != '' && $index_type != 'BTREE') {
			db_install_execute('ALTER TABLE poller_output_boost_local_data_ids
				DROP INDEX process_handler,
				ADD INDEX process_handler USING BTREE (process_handler)');
		}
	}

	db_install_add_column('host_snmp_query', ['name' => 'reindex_last_runtime', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP']);
	db_install_add_column('host_snmp_query', ['name' => 'reindex_last_duration', 'type' => 'double', 'unsigned' => true, 'NULL' => false, 'default' => '0']);

	db_install_execute('UPDATE data_input_data AS did
		INNER JOIN data_template_data AS dtd
		ON did.data_template_data_id = dtd.id
		SET did.local_data_id = dtd.local_data_id, did.data_template_id = dtd.data_template_id');

	db_install_execute('UPDATE data_input_data AS did
		INNER JOIN data_template_data AS dtd
		ON did.data_template_data_id = dtd.id
		INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id
		SET did.host_id = dl.host_id');

	// the Automatically Trust Signer control is gone; a Package key is only
	// trusted through the accept action now
	db_install_execute('DELETE FROM settings WHERE name = "trust_signer"');

	$data               = [];
	$data['columns'][]  = ['name' => 'plugin', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'description', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'author', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'webpage', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'tag_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'published_at', 'type' => 'timestamp', 'NULL' => true];
	$data['columns'][]  = ['name' => 'compat', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'requires', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'body', 'type' => 'blob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'info', 'type' => 'blob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'readme', 'type' => 'blob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'changelog', 'type' => 'blob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'archive', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => true, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]  = ['name' => 'is_branch', 'unsigned' => true, 'type' => 'tinyint(1)', 'NULL' => false, 'default' => '0'];
	$data['primary']    = 'plugin`,`tag_name';
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	$had_branch_flag    = db_column_exists('plugin_available', 'is_branch');

	db_install_update_table('plugin_available', $data);

	// Rows fetched before is_branch existed do not record whether they came
	// from a branch, and their archives were requested by an ambiguous ref.
	// They are a download cache, so drop them once; the next fetch rebuilds them.
	if (!$had_branch_flag) {
		db_install_execute('DELETE FROM plugin_available');
	}

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'plugin', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'description', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'author', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'webpage', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'user_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'version', 'type' => 'varchar(10)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'requires', 'type' => 'varchar(128)', 'NULL' => true, 'default' => ''];
	$data['columns'][]  = ['name' => 'compat', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'dir_md5sum', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => true];
	$data['columns'][]  = ['name' => 'archive_note', 'type' => 'varchar(256)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'archive', 'type' => 'longblob', 'NULL' => true];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'directory', 'columns' => ['plugin']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('plugin_archive', $data);

	// Not sure why we were adding this...
	// db_install_add_column('user_domains', array('name' => 'tls_verify', 'type' => 'int', 'NULL' => false, 'default' => '0'));

	db_install_execute('UPDATE host AS h
		LEFT JOIN sites AS s
		ON s.id = h.site_id
		SET status = 0
		WHERE IFNULL(h.disabled,"") = "on"
		OR IFNULL(s.disabled, "") = "on"');

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '1'];
	$data['columns'][]  = ['name' => 'total_time', 'type' => 'double', 'NULL' => true];
	$data['columns'][]  = ['name' => 'time', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['primary']    = 'id';
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('poller_time_stats', $data);

	$ldap_converted = read_config_option('install_ldap_builtin');

	if (!$ldap_converted) {
		ldap_convert_1_3_0();
	}

	upgrade_dsstats();

	$data               = [];
	$data['columns'][]  = ['name' => 'host_id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'dimension', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'value', 'type' => 'varchar(8192)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'time_to_live', 'type' => 'int(11)', 'NULL' => false, 'default' => '-1'];
	$data['columns'][]  = ['name' => 'last_updated', 'type' => 'timestamp', 'NULL' => true, 'default' => 'CURRENT_TIMESTAMP'];
	$data['primary']    = 'host_id`,`dimension`,`time_to_live';
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('host_value_cache', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'stats_command', 'type' => 'blob', 'NULL' => false, 'default' => ''];
	$data['primary']    = 'local_data_id';
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds the RRDfile Stats Commands';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('data_source_stats_command_cache', $data);

	install_unlink('aggregate_items.php');
	install_unlink('color_template_items.php');
	install_unlink('graphs_items.php');
	install_unlink('graph_templates_items.php');
	install_unlink('graph_templates_inputs.php');

	// create new automation template rules table
	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'rule_type', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'rule_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'sequence', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '1'];
	$data['columns'][]  = ['name' => 'exit_rules', 'type' => 'char(2)', 'NULL' => false, 'default' => ''];
	$data['primary']    = 'template_id`,`rule_type`,`rule_id';
	$data['keys'][]     = ['name' => 'id', 'columns' => ['id']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds mappings of Automation Templates to Rules';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('automation_templates_rules', $data);

	// add automation hashes
	$tables = [
		'automation_graph_rule_items',
		'automation_graph_rules',
		'automation_match_rule_items',
		'automation_networks',
		'automation_templates',
		'automation_snmp',
		'automation_snmp_items',
		'automation_tree_rules',
		'automation_tree_rule_items'
	];

	foreach ($tables as $table) {
		if (!db_column_exists($table, 'hash')) {
			db_install_execute("ALTER TABLE $table
				ADD COLUMN hash VARCHAR(32) NOT NULL DEFAULT '' AFTER id");

			$rows = db_fetch_assoc("SELECT id
				FROM $table
				WHERE hash = ''");

			if (cacti_sizeof($rows)) {
				foreach ($rows as $row) {
					$hash = generate_hash();

					db_install_execute("UPDATE $table
						SET hash = ?
						WHERE id = ?",
						[$hash, $row['id']]);
				}
			}
		}
	}

	if (!db_column_exists('automation_devices', 'host_id')) {
		db_install_execute("ALTER TABLE automation_devices ADD COLUMN host_id INT UNSIGNED NOT NULL DEFAULT '0' AFTER network_id");
	}

	if (!db_column_exists('automation_templates', 'description_pattern')) {
		db_install_execute("ALTER TABLE automation_templates ADD COLUMN description_pattern varchar(128) DEFAULT '' AFTER sysOid");
	}

	if (!db_column_exists('automation_templates', 'populate_location')) {
		db_install_execute("ALTER TABLE automation_templates ADD COLUMN populate_location char(2) DEFAULT '' AFTER description_pattern");
	}

	if (!db_column_exists('automation_networks', 'ignore_ips')) {
		db_install_execute("ALTER TABLE automation_networks ADD COLUMN ignore_ips varchar(1024) NOT NULL DEFAULT '' AFTER subnet_range");
	}

	if (!db_column_exists('reports', 'notify_list')) {
		db_install_execute("ALTER TABLE reports ADD COLUMN notify_list int(10) unsigned NOT NULL DEFAULT '0' AFTER bcc");
	}

	if (!db_column_exists('poller_output_boost', 'last_updated')) {
		db_install_execute('ALTER TABLE poller_output_boost
			ADD COLUMN last_updated timestamp NOT NULL default CURRENT_TIMESTAMP,
			ADD INDEX last_updated(last_updated)');
	}

	db_install_execute("ALTER TABLE `settings` MODIFY `name` varchar(255) not null default ''");
	db_install_execute("ALTER TABLE `settings_user` MODIFY `name` varchar(255) not null default ''");

	$tables = [
		'aggregate_graph_templates' => [
			'after'   => 'user_id',
			'columns' => 'graphs',
		],
		'cdef' => [
			'after'   => 'name',
			'columns' => 'graphs, templates',
		],
		'colors' => [
			'after'   => 'read_only',
			'columns' => 'graphs, templates',
		],
		'color_templates' => [
			'after'   => 'name',
			'columns' => 'graphs, templates',
		],
		'host' => [
			'after'   => 'disabled',
			'columns' => 'graphs, data_sources',
		],
		'data_input' => [
			'after'   => 'type_id',
			'columns' => 'data_sources, templates',
		],
		'data_source_profiles' => [
			'after'   => 'default',
			'columns' => 'data_sources, templates',
		],
		'data_template' => [
			'after'   => 'name',
			'columns' => 'data_sources',
		],
		'graph_templates' => [
			'after'   => 'test_source',
			'columns' => 'graphs',
		],
		'graph_templates_gprint' => [
			'after'   => 'gprint_text',
			'columns' => 'graphs, templates',
		],
		'host_template' => [
			'after'   => 'class',
			'columns' => 'devices',
		],
		'sites' => [
			'after'   => 'notes',
			'columns' => 'devices',
		],
		'poller' => [
			'after'   => 'sync_interval',
			'columns' => 'devices',
		],
		'snmp_query' => [
			'after'   => 'data_input_id',
			'columns' => 'graphs, templates',
		],
		'vdef' => [
			'after'   => 'name',
			'columns' => 'graphs, templates',
		],
	];

	foreach ($tables as $table_name => $attribs) {
		$columns = explode(',', $attribs['columns']);
		$after   = $attribs['after'];
		$alter   = '';
		$count   = 0;

		foreach ($columns as $column) {
			$column = trim($column);

			if (!db_column_exists($table_name, $column)) {
				if ($alter == '') {
					$alter .= 'ALTER TABLE `' . $table_name . '`';
				}

				$alter .= ($count > 0 ? ',' : '') . " ADD COLUMN `$column` int(10) UNSIGNED NOT NULL default '0' AFTER `$after`";

				$count++;

				$after = $column;
			}
		}

		if ($alter != '') {
			db_install_execute($alter);
		}
	}

	object_cache_update_device_totals();
	object_cache_update_data_source_totals();
	object_cache_update_graph_totals();
	object_cache_update_aggregate_totals();

	// remove legacy files from old cacti releases
	prune_deprecated_files();

	upgrade_retired_themes_1_3_0();

	upgrade_input_data_1_3_0();

	upgrade_user_auth_disabled_reason_1_3_0();

	// the database connection of each registered process, so a process killed for running too
	// long does not leave its statement running on the server
	db_install_add_column('processes', ['name' => 'connection_id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'timeout']);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => 'on'];
	$data['columns'][]  = ['name' => 'default', 'type' => 'char(2)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'repo_type', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'repo_location', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'repo_branch', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'repo_api_key', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'location_branch', 'columns' => ['repo_location', 'repo_branch']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds Repository Locations that hold Packages';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('package_repositories', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'md5sum', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'author', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'homepage', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'email_address', 'type' => 'varchar(60)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'public_key', 'type' => 'varchar(768)', 'NULL' => true, 'default' => ''];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'md5sum', 'columns' => ['md5sum'], 'unique' => true];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Hold Trusted Package Public Keys';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('package_public_keys', $data);

	$repos[] = [1, 'Local Packages', 'on', 'on', 1, '/var/www/html/cacti/install/templates', '', ''];
	$repos[] = [2, 'TheWitness Percona', 'on', '', 0, 'https://github.com/TheWitness/percona_packages', 'main', ''];

	$repo_cnt = db_fetch_cell('SELECT COUNT(*) FROM package_repositories');

	// example repositories
	if ($repo_cnt == 0) {
		foreach ($repos as $r) {
			db_install_execute('INSERT INTO package_repositories
				(id, name, enabled, `default`, repo_type, repo_location, repo_branch, repo_api_key)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?)', $r);
		}
	}

	// add package meta information to the host_template table
	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'version', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'tags', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'author', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'email', 'type' => 'varchar(60)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'homepage', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'copyright', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'installation', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'name', 'columns' => ['name']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('host_template', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'host_template_id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'version', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'tags', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'author', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'email', 'type' => 'varchar(60)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'homepage', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'copyright', 'type' => 'varchar(40)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'installation', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'archive_note', 'type' => 'varchar(256)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'archive_date', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]  = ['name' => 'archive_md5sum', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'archive', 'type' => 'longblob', 'NULL' => true];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'host_template_id', 'columns' => ['host_template_id']];
	$data['keys'][]     = ['name' => 'name', 'columns' => ['name']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('host_template_archive', $data);

	// provide the primary admin access to packages
	$admin = read_config_option('admin_user');

	if ($admin > 0) {
		db_install_execute('REPLACE INTO user_auth_realm
			(realm_id, user_id)
			VALUES (29, ?)', [$admin]);
	}

	$data               = [];
	$data['columns'][]  = ['name' => 'user_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'hash', 'type' => 'varchar(100)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'expiry', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['primary']    = 'user_id`,`expiry';
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Table that Contains User Password Reset Hashes';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('user_auth_reset_hashes', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'source', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'source_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'report_output_type', 'type' => 'varchar(5)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'report_raw_data', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'report_raw_output', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'report_txt_output', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'report_html_output', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'report_attachments', 'type' => 'longblob', 'NULL' => true];
	$data['columns'][]  = ['name' => 'notification', 'type' => 'blob', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'send_type', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'send_time', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]  = ['name' => 'run_time', 'type' => 'double', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'sent_by', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'sent_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '-1'];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'source', 'columns' => ['source']];
	$data['keys'][]     = ['name' => 'source_id', 'columns' => ['source_id']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds All Cacti Report Output';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('reports_log', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'source', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'source_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'status', 'type' => 'varchar(10)', 'NULL' => false, 'default' => 'pending'];
	$data['columns'][]  = ['name' => 'scheduled_time', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['columns'][]  = ['name' => 'start_time', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00'];
	$data['columns'][]  = ['name' => 'run_command', 'type' => 'varchar(512)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'run_timeout', 'type' => 'int(11)', 'NULL' => false, 'default' => '60'];
	$data['columns'][]  = ['name' => 'notification', 'type' => 'blob', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'request_type', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'requested_by', 'type' => 'varchar(20)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'requested_id', 'type' => 'int(11)', 'NULL' => false, 'default' => '-1'];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'source', 'columns' => ['source']];
	$data['keys'][]     = ['name' => 'source_id', 'columns' => ['source_id']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds Scheduled Reports';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('reports_queued', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'message_id', 'type' => 'char(32)', 'NULL' => false];
	$data['columns'][]  = ['name' => 'queue_name', 'type' => 'varchar(64)', 'NULL' => false];
	$data['columns'][]  = ['name' => 'topic', 'type' => 'varchar(128)', 'NULL' => false];
	$data['columns'][]  = ['name' => 'message_type', 'type' => 'varchar(191)', 'NULL' => false];
	$data['columns'][]  = ['name' => 'payload', 'type' => 'longblob', 'NULL' => false];
	$data['columns'][]  = ['name' => 'metadata', 'type' => 'blob', 'NULL' => false];
	$data['columns'][]  = ['name' => 'status', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'pending'];
	$data['columns'][]  = ['name' => 'priority', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '50'];
	$data['columns'][]  = ['name' => 'available_at', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]  = ['name' => 'reserved_until', 'type' => 'timestamp', 'NULL' => true];
	$data['columns'][]  = ['name' => 'reservation_token', 'type' => 'char(48)', 'NULL' => true];
	$data['columns'][]  = ['name' => 'attempts', 'unsigned' => true, 'type' => 'smallint(5)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'max_attempts', 'unsigned' => true, 'type' => 'smallint(5)', 'NULL' => false, 'default' => '5'];
	$data['columns'][]  = ['name' => 'last_error', 'type' => 'text', 'NULL' => true];
	$data['columns'][]  = ['name' => 'created_at', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP'];
	$data['columns'][]  = ['name' => 'completed_at', 'type' => 'timestamp', 'NULL' => true];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'message_id', 'columns' => ['message_id'], 'unique' => true];
	$data['keys'][]     = ['name' => 'queue_ready', 'columns' => ['queue_name', 'status', 'priority', 'available_at', 'id']];
	$data['keys'][]     = ['name' => 'queue_terminal', 'columns' => ['queue_name', 'status', 'completed_at']];
	$data['keys'][]     = ['name' => 'status_completed', 'columns' => ['status', 'completed_at']];
	$data['keys'][]     = ['name' => 'reservation_token', 'columns' => ['reservation_token']];
	$data['keys'][]     = ['name' => 'queue_reap', 'columns' => ['queue_name', 'status', 'reserved_until']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Cacti asynchronous queue messages';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('queue_messages', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'host_id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '1'];
	$data['columns'][]  = ['name' => 'errors', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'local_data_ids', 'type' => 'text', 'NULL' => true];
	$data['primary']    = 'host_id';
	$data['keys'][]     = ['name' => 'poller_id', 'columns' => ['poller_id']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['comment']    = 'Holds Device Error buffer for Spine';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('host_errors', $data);

	$data               = [];
	$data['columns'][]  = ['name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true];
	$data['columns'][]  = ['name' => 'data_template_id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'host_id', 'unsigned' => true, 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'snmp_query_id', 'type' => 'mediumint(8)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'snmp_index', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''];
	$data['columns'][]  = ['name' => 'orphan', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '0'];
	$data['columns'][]  = ['name' => 'errored', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '0'];
	$data['primary']    = 'id';
	$data['keys'][]     = ['name' => 'host_id_snmp_query_id', 'columns' => ['host_id', 'snmp_query_id']];
	$data['keys'][]     = ['name' => 'snmp_index', 'columns' => ['snmp_index']];
	$data['keys'][]     = ['name' => 'data_template_id', 'columns' => ['data_template_id']];
	$data['keys'][]     = ['name' => 'snmp_query_id', 'columns' => ['snmp_query_id']];
	$data['keys'][]     = ['name' => 'orphan', 'columns' => ['orphan']];
	$data['keys'][]     = ['name' => 'errored', 'columns' => ['errored']];
	$data['type']       = 'InnoDB';
	$data['charset']    = 'utf8mb4';
	$data['collate']    = 'utf8mb4_unicode_ci';
	$data['row_format'] = 'Dynamic';
	db_install_update_table('data_local', $data);

	// clear up setting change
	$exists = db_fetch_cell_prepared('SELECT name FROM settings WHERE name = "business_hours_hideWeekends"');

	if ($exists != '') {
		$exists = db_fetch_cell_prepared('SELECT name FROM settings WHERE name = "business_hours_hide_weekends"');

		if ($exists != '') {
			db_install_execute('DELETE FROM settings WHERE name = "business_hours_hideWeekends"');
		} else {
			db_install_execute('UPDATE settings SET name = "business_hours_hide_weekends" WHERE name = "business_hours_hideWeekends"');
		}
	}

	upgrade_reports();

	if (db_table_exists('user_domains') && !db_column_exists('user_domains', 'debug')) {
		db_install_execute('ALTER TABLE user_domains ADD COLUMN debug CHAR(2) default "" AFTER enabled');
	}

	if (db_table_exists('user_domains_ldap') && !db_column_exists('user_domains_ldap', 'network_timeout')) {
		db_install_execute('ALTER TABLE user_domains_ldap ADD COLUMN network_timeout INT unsigned NOT NULL default 2 AFTER proto_version');
	}

	if (db_table_exists('user_domains_ldap') && !db_column_exists('user_domains_ldap', 'bind_timeout')) {
		db_install_execute('ALTER TABLE  user_domains_ldap ADD COLUMN bind_timeout INT unsigned NOT NULL default 2 AFTER network_timeout');
	}

	upgrade_audit_1_3_0();

	// Runs last: reads the now schema-complete user_domains/user_domains_ldap
	// rows (every legacy column above has landed) before dropping them.
	login_providers_convert_1_3_0();

	upgrade_admin_notifications_1_3_0();
}

/**
 * Lets the OpenID Connect providers that already exist link their accounts on
 * the next sign-in.
 *
 * Their accounts were created before identity links existed and have none,
 * so without this an upgrade would lock them out. Automatic linking covers
 * only the accounts recorded here, which are the provider's accounts that
 * exist now, and stops 90 days from now; OpenIdLoginProvider enforces both
 * and also leaves out any account with permissions beyond viewing graphs.
 *
 * A provider saved since then already stores the setting, on or off, and is
 * left alone, so the upgrade can run again safely. A provider turned on by an
 * earlier develop build of this step recorded the highest account id instead
 * of the accounts; its accounts up to that id are recorded now, keeping its
 * window. Providers created later default to off.
 */
function upgrade_oidc_link_legacy_1_3_0() : void {
	// Asked directly: db_table_exists() caches its answer for the process.
	if (!db_fetch_cell_prepared('SHOW TABLES LIKE ?', ['login_providers'])) {
		return;
	}

	$providers = db_install_fetch_assoc('SELECT id, name, parameters FROM login_providers WHERE type = ?', [PROVIDER_TYPE_OPENID]);

	foreach ($providers['data'] ?? [] as $provider) {
		$parameters = json_decode((string) $provider['parameters'], true);
		$parameters = is_array($parameters) ? $parameters : [];
		$since      = (int) ($parameters['link_legacy_since'] ?? 0);
		$maxUser    = $parameters['link_legacy_max_user'] ?? null;

		// A saved choice is kept, and so is a window whose accounts are recorded.
		if (array_key_exists('link_legacy', $parameters) && ($parameters['link_legacy'] !== 'on' || ($since > 0 && $maxUser === null))) {
			continue;
		}

		$converted = $since > 0;

		// A provider turned on without a window by an earlier develop build
		// gets one now, like a provider that never had the setting.
		if ($since <= 0) {
			$since   = time();
			$maxUser = null;
		}

		$realm = 1000 + (int) $provider['id'];

		// The accounts are recorded before the window is stored, so a run that
		// stops in between is repeated in full the next time.
		db_install_execute('DELETE FROM user_auth_identity_legacy WHERE provider_id = ?', [$provider['id']]);

		$status = $maxUser === null
			? db_install_execute('INSERT INTO user_auth_identity_legacy (provider_id, user_id) SELECT ?, id FROM user_auth WHERE realm = ?', [$provider['id'], $realm])
			: db_install_execute('INSERT INTO user_auth_identity_legacy (provider_id, user_id) SELECT ?, id FROM user_auth WHERE realm = ? AND id <= ?', [$provider['id'], $realm, (int) $maxUser]);

		if ($status !== DB_STATUS_SUCCESS) {
			continue;
		}

		unset($parameters['link_legacy_max_user']);

		$parameters['link_legacy']       = 'on';
		$parameters['link_legacy_since'] = $since;

		$status = db_install_execute('UPDATE login_providers SET parameters = ? WHERE id = ?', [json_encode($parameters), $provider['id']]);

		if ($status === DB_STATUS_SUCCESS) {
			$accounts = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth_identity_legacy WHERE provider_id = ?', [$provider['id']]);

			cacti_log(sprintf("SECURITY: Upgrade %s 'Link Accounts Created Before Identity Linking' for Login Provider '%s' (id %d) until %s, for its %d existing accounts", $converted ? 'recorded the accounts covered by' : 'turned on', $provider['name'], $provider['id'], date('Y-m-d', $since + 90 * 86400), $accounts), false, 'AUTH');
		}
	}
}

/**
 * upgrade_http_data_input - Add the system Data Input Method behind
 * POLLER_ACTION_HTTP.  Rows are matched by hash so a re-run is harmless.
 *
 * @return void
 */
function upgrade_http_data_input() : void {
	$hash = '5d4a0c2b7f8e41a69b3c1e07d2f6a8b4';

	$fields = [
		'c820554f5bb571ea8623c537e474d0ba' => ['Endpoint URL', 'url', 1, 'http_url', '^https?:', ''],
		'f70df4b13a7e8d8a4f5747367f35e4b9' => ['JSON Pointer', 'json_pointer', 2, 'http_json_pointer', '^(|/.*)$', 'on'],
		'adce4cbc4b8e0cbfa6523aeef61d72ad' => ['Scale Factor', 'scale', 3, 'http_scale', '^(|-?([0-9]+[.]?[0-9]*|[.][0-9]+)([eE][-+]?[0-9]+)?)$', 'on'],
		'c0375ea5153e802f09700bb54cce49b5' => ['Timeout (seconds)', 'timeout', 4, 'http_timeout', '^(|0*([1-9]|[1-5][0-9])([.][0-9]*)?|0*60([.]0*)?|0*[.][0-9]*[1-9][0-9]*)$', 'on'],
	];

	db_install_execute("INSERT INTO data_input (hash, name, input_string, type_id)
		SELECT ?, 'Get HTTP JSON Data', '', ?
		FROM DUAL
		WHERE NOT EXISTS (SELECT 1 FROM data_input WHERE hash = ?)",
		[$hash, DATA_INPUT_TYPE_HTTP, $hash]);

	$data_input_id = db_fetch_cell_prepared('SELECT id FROM data_input WHERE hash = ?', [$hash]);

	foreach ($fields as $field_hash => [$name, $data_name, $sequence, $type_code, $regexp_match, $allow_nulls]) {
		db_install_execute("INSERT INTO data_input_fields
			(hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls)
			SELECT ?, ?, ?, ?, 'in', '', ?, ?, ?, ?
			FROM DUAL
			WHERE NOT EXISTS (SELECT 1 FROM data_input_fields WHERE hash = ?)",
			[$field_hash, $data_input_id, $name, $data_name, $sequence, $type_code, $regexp_match, $allow_nulls, $field_hash]);
	}

	// An earlier build stored a Timeout regexp that accepted 0 and values above
	// 60 seconds, which the poller refuses.  A regexp changed since is kept.
	db_install_execute('UPDATE data_input_fields
		SET regexp_match = ?
		WHERE hash = ?
		AND regexp_match = ?',
		[$fields['c0375ea5153e802f09700bb54cce49b5'][4], 'c0375ea5153e802f09700bb54cce49b5', '^(|[0-9]+[.]?[0-9]*|[.][0-9]+)$']);
}

/**
 * Bring poller_output_boost_processes up to the 1.3.0 layout.
 *
 * Nothing stops cron from starting poller_boost.php while the installer runs,
 * so boost can be mid-run here.  Emptying the table would discard the
 * completion rows the parent counts to decide whether every child finished,
 * leaving it to drain early, warn about a crashed child and hold the run's
 * archive tables.  Only the rows written before run_id existed have to go:
 * the two ALTERs default all of them to ('', 0), which the new UNIQUE key
 * cannot accept.  A child of an in-flight run records a 32 character run_id
 * and keeps its row.
 */
function upgrade_boost_process_table() : void {
	if (!db_table_exists('poller_output_boost_processes')) {
		db_install_execute('CREATE TABLE `poller_output_boost_processes` (
			`sock_int_value` bigint(20) unsigned NOT NULL auto_increment,
			`run_id` char(32) NOT NULL default \'\',
			`child_id` int(10) unsigned NOT NULL default 0,
			`status` varchar(255) default NULL,
			PRIMARY KEY (`sock_int_value`),
			UNIQUE KEY `run_child` (`run_id`, `child_id`)
		) ENGINE=MEMORY');

		return;
	}

	db_install_add_column('poller_output_boost_processes', ['name' => 'run_id', 'type' => 'char(32)', 'NULL' => false, 'default' => '', 'after' => 'sock_int_value']);
	db_install_add_column('poller_output_boost_processes', ['name' => 'child_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'run_id']);

	db_install_execute('DELETE FROM poller_output_boost_processes WHERE run_id = ?', ['']);

	db_install_add_key('poller_output_boost_processes', 'UNIQUE', 'run_child', ['run_id', 'child_id']);
}

/** Install aggregate automation settings and ownership without enabling existing templates. */
function upgrade_aggregate_automation_schema() : void {
	$columns = [
		['name' => 'automation_enabled', 'type' => 'char(2)', 'default' => ''],
		['name' => 'automation_pattern', 'type' => 'varchar(512)', 'default' => ''],
		['name' => 'automation_title', 'type' => 'varchar(255)', 'default' => '|host_description| - |aggregate_template_name|'],
		['name' => 'automation_host_template_id', 'type' => 'int(10)', 'unsigned' => true, 'default' => '0'],
		['name' => 'automation_max_members', 'type' => 'int(10)', 'unsigned' => true, 'default' => '1000'],
	];

	foreach ($columns as $column) {
		$column['NULL'] = false;
		db_install_add_column('aggregate_graph_templates', $column);
	}
	db_install_execute("CREATE TABLE IF NOT EXISTS automation_aggregate_graphs (
		aggregate_template_id int(10) unsigned NOT NULL,
		host_id int(10) unsigned NOT NULL,
		local_graph_id int(10) unsigned NOT NULL,
		configuration_hash char(64) NOT NULL,
		PRIMARY KEY (aggregate_template_id, host_id),
		UNIQUE KEY local_graph_id (local_graph_id)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Aggregate Automation Ownership'");
}

/**
 * Gives rrdcheck and user_log an auto_increment primary key.
 *
 * rrdcheck had no key at all. user_log was keyed on (username, user_id, time),
 * so a second event for one user inside the same second collided and its
 * INSERT IGNORE stored nothing. That key stays as a plain index.
 *
 * Adding the key rebuilds the table, which took minutes and gigabytes on a
 * large user_log or a never pruned rrdcheck. Instead, an empty copy of each
 * table gets the key, the two are swapped in one RENAME, and the old table is
 * kept as log_retention_old_table(). The rows inside the retention window are
 * then copied back in the background by install/log_retention_copy.php, and
 * poller_maintenance.php starts that copy again until it is done.
 */
function upgrade_rrdcheck_user_log_keys() : void {
	include_once(CACTI_PATH_LIBRARY . '/log_retention.php');

	// An auto_increment column has to be added together with the key over it.
	$changes = [
		'rrdcheck' => 'ADD COLUMN `id` bigint(20) unsigned NOT NULL auto_increment FIRST, ADD PRIMARY KEY (`id`)',
		'user_log' => 'DROP PRIMARY KEY, ADD COLUMN `id` bigint(20) unsigned NOT NULL auto_increment FIRST, ADD PRIMARY KEY (`id`)',
	];

	$deferred = false;

	foreach ($changes as $table => $change) {
		if (!db_table_exists($table, false) || db_column_exists($table, 'id', false)) {
			continue;
		}

		// Nothing writes to the copy, so one left by an interrupted upgrade is empty.
		$new = $table . '_new';

		db_install_execute('DROP TABLE IF EXISTS `' . $new . '`');

		if (db_install_execute('CREATE TABLE `' . $new . '` LIKE `' . $table . '`') != DB_STATUS_SUCCESS) {
			continue;
		}

		if (db_install_execute('ALTER TABLE `' . $new . '` ' . $change) != DB_STATUS_SUCCESS) {
			continue;
		}

		if (db_install_execute('RENAME TABLE `' . $table . '` TO `' . log_retention_old_table($table) . '`, `' . $new . '` TO `' . $table . '`') == DB_STATUS_SUCCESS) {
			$deferred = true;
		}
	}

	db_install_add_key('rrdcheck', 'INDEX', 'local_data_id', ['local_data_id']);
	db_install_add_key('user_log', 'INDEX', 'username_user_id_time', ['username', 'user_id', 'time']);

	// The retention purge and the copy back select by date.
	db_install_add_key('rrdcheck', 'INDEX', 'test_date', ['test_date']);
	db_install_add_key('user_log', 'INDEX', 'time', ['time']);

	if ($deferred) {
		cacti_log('NOTE: ' . log_retention_notice(), true, 'INSTALL');

		log_retention_launch_copy();
	}
}

/**
 * Let only one process register a task, and replicate the registry on a
 * database cluster.
 *
 * The processes table shipped as a MEMORY table keyed on the pid, so two
 * processes could both register one task, and each node of a cluster kept its
 * own copy.  The unique key cannot be added while two rows describe one task,
 * so the older of each pair is removed first.
 */
function upgrade_processes_table() : void {
	if (!db_table_exists('processes')) {
		return;
	}

	db_install_execute('DELETE older
		FROM processes AS older
		INNER JOIN processes AS newer
			ON older.tasktype = newer.tasktype
			AND older.taskname = newer.taskname
			AND older.taskid = newer.taskid
			AND older.id < newer.id');

	$engine = db_fetch_cell("SELECT ENGINE
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = 'processes'");

	if (strcasecmp((string) $engine, 'InnoDB') != 0) {
		db_install_execute('ALTER TABLE processes ENGINE=InnoDB ROW_FORMAT=Dynamic');
	}

	// pushout task types carry their host and template filters, e.g. pushout:hi:1,ht:2,dt:3
	$width = db_fetch_cell("SELECT CHARACTER_MAXIMUM_LENGTH
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = 'processes'
		AND COLUMN_NAME = 'tasktype'");

	if ((int) $width < 64) {
		db_install_execute("ALTER TABLE processes MODIFY tasktype varchar(64) NOT NULL default ''");
	}

	db_install_add_key('processes', 'UNIQUE', 'task', ['tasktype', 'taskname', 'taskid']);

	// a pid only identifies a process on the host that registered it
	db_install_add_column('processes', ['name' => 'hostname', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '', 'after' => 'last_update']);
}

function upgrade_reports() : void {
	require_once(CACTI_PATH_BASE . '/lib/api_scheduler.php');

	if (!db_column_exists('reports', 'next_start')) {
		db_install_execute("ALTER TABLE reports
			ADD COLUMN `sched_type` int(10) unsigned NOT NULL default '0' AFTER name,
			ADD COLUMN `run_limit` int(10) unsigned default '0' AFTER sched_type,
			ADD COLUMN `start_at` varchar(20) default NULL AFTER run_limit,
			ADD COLUMN `next_start` timestamp NOT NULL default '0000-00-00 00:00:00' AFTER start_at,
			ADD COLUMN `recur_every` int(10) unsigned default '1' AFTER next_start,
			ADD COLUMN `day_of_week` varchar(45) default NULL AFTER recur_every,
			ADD COLUMN `month` varchar(45) default NULL AFTER day_of_week,
			ADD COLUMN `day_of_month` varchar(45) default NULL AFTER month,
			ADD COLUMN `monthly_week` varchar(45) default NULL AFTER day_of_month,
			ADD COLUMN `monthly_day` varchar(45) default NULL AFTER monthly_week,
			ADD COLUMN `last_runtime` double NOT NULL default '0' AFTER monthly_day,
			ADD COLUMN `last_started` timestamp NOT NULL default '0000-00-00 00:00:00' AFTER last_runtime,
			ADD COLUMN `last_status` varchar(128) NOT NULL default '' AFTER last_started,
			ADD INDEX `last_started` (`last_started`),
			ADD INDEX `next_start` (`next_start`)");

		// migrate the schedules as close as possible
		$reports = db_fetch_assoc('SELECT * FROM reports');

		// drop legacy columns
		// `intrvl` smallint(2) unsigned NOT NULL default '0', - Sched type
		//		10 - Minute, -- Attempt to convert to Hours
		//		11 - Hours,  -- Keep
		//		1 - Days,    -- Keep
		//		2 - Weeks,   -- Keep
		//		3 - Months Day of Month, -- Have to Figure it out - Same as Scheduler
		//		4 - Months Day of Week,  -- Have to Figure it out - Every X day of Week in a Month
		//		5 - Yearly -- Drop
		//
		// `count` smallint(2) unsigned NOT NULL default '0',   - Interval Frequency - Have to figure out for 3 and 4
		// `offset` int(10) unsigned NOT NULL default '0',      - Internal for Calculating next runtime
		// `mailtime` bigint(20) unsigned NOT NULL default '0', - Next time for send - next_start
		// `lastsent` bigint(20) unsigned NOT NULL default '0', - Last Send Time - last_started

		if (cacti_sizeof($reports)) {
			// Get the enabled status and store
			foreach ($reports as $r) {
				$enabled[$r['id']] = $r['enabled'];
			}

			db_install_execute('ALTER TABLE reports DROP COLUMN enabled');
			db_install_execute('ALTER TABLE reports ADD COLUMN enabled char(2) NOT NULL default "" AFTER name');

			foreach ($reports as $r) {
				switch($r['intrvl']) {
					case 10: // Minutes
						cacti_log(sprintf('WARNING: Minute level Reports are no longer supported.  Disabling Report \'%s\'', $r['name']), false, 'INSTALL');

						db_install_execute('UPDATE reports
							SET sched_type = 1,
							enabled = "",
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
					case 11: // Hours
						db_install_execute('UPDATE reports
							SET sched_type = ?,
							enabled = ?,
							recur_every = ?,
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								6,
								$enabled[$r['id']],
								$r['count'],
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
					case 1:  // Days
					case 2:  // Weeks
						db_install_execute('UPDATE reports
							SET sched_type = ?,
							enabled = ?,
							recur_every = ?,
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								$r['intrvl'] + 1,
								$enabled[$r['id']],
								$r['count'],
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
					case 3:  // Month, Day of Month
						db_install_execute('UPDATE reports
							SET sched_type = ?,
							enabled = ?,
							day_of_month = ?,
							month = ?,
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								$r['intrvl'] + 1,
								$enabled[$r['id']],
								$r['count'],
								'1,2,3,4,5,6,7,8,9,10,11,12',
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
					case 4:  // Month, Day of Week
						db_install_execute('UPDATE reports
							SET sched_type = ?,
							enabled = ?,
							day_of_week = ?,
							monthly_week = ?,
							month = ?,
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								$r['intrvl'] + 1,
								$enabled[$r['id']],
								$r['count'],
								'1,2,3,4',
								'1,2,3,4,5,6,7,8,9,10,11,12',
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
					case 5:  // Yearly
						cacti_log(sprintf('WARNING: Yearly Reports are no longer supported.  Disabling Report \'%s\'', $r['name']), false, 'INSTALL');

						db_install_execute('UPDATE reports
							SET sched_type = 1,
							enabled = "",
							next_start = ?,
							last_started = ?
							WHERE id = ?',
							[
								$r['mailtime'],
								$r['lastsent'],
								$r['id']
							]
						);

						break;
				}
			}
		} else {
			db_install_execute('ALTER TABLE reports DROP COLUMN enabled');
			db_install_execute('ALTER TABLE reports ADD COLUMN enabled char(2) NOT NULL default "" AFTER name');
		}

		db_install_execute('ALTER TABLE reports
			DROP COLUMN `intrvl`,
			DROP COLUMN `offset`,
			DROP COLUMN `count`,
			DROP COLUMN `mailtime`,
			DROP COLUMN `lastsent`');
	}

	// get rid of legacy Lotus Notes setting
	db_install_execute('DELETE FROM settings WHERE name = ?', ['reports_allow_ln']);
	db_install_execute('UPDATE reports SET attachment_type = ? WHERE attachment_type = ?', [REPORTS_TYPE_INLINE_PNG, 91]);
	db_install_execute('UPDATE reports SET attachment_type = ? WHERE attachment_type = ?', [REPORTS_TYPE_INLINE_JPG, 92]);
	db_install_execute('UPDATE reports SET attachment_type = ? WHERE attachment_type = ?', [REPORTS_TYPE_INLINE_GIF, 93]);
}

/**
 * Renames "User Domains" to "Login Providers": collapses `user_domains` and
 * `user_domains_ldap` into a single `login_providers` table, moving every
 * LDAP/AD connection attribute into a `parameters` JSON column so SAML2 and
 * OpenID providers (which have no legacy table of their own) can use the
 * same column for their settings.
 *
 * Runs after ldap_convert_1_3_0(), so a legacy single-LDAP config has already
 * landed in user_domains/user_domains_ldap and is migrated along with it.
 * Provider ids are carried over unchanged (old domain_id becomes the new id)
 * so existing user_auth.realm values (1000 + domain_id) keep resolving.
 *
 * Resumable by design: CREATE/INSERT use IF NOT EXISTS/ON DUPLICATE KEY
 * UPDATE and the legacy tables are only dropped after every row has been
 * carried over, so an upgrade interrupted partway through (crash, timeout)
 * can simply be re-run to completion instead of leaving a half-migrated,
 * unrecoverable login_providers table.
 */
function login_providers_convert_1_3_0() : void {
	db_install_execute("CREATE TABLE IF NOT EXISTS login_providers (
		id int(10) unsigned NOT NULL AUTO_INCREMENT,
		name varchar(64) NOT NULL default '',
		description varchar(255) NOT NULL default '',
		type tinyint(3) unsigned NOT NULL default '1',
		button_label varchar(50) NOT NULL default '',
		enabled char(2) NOT NULL default 'on',
		debug char(2) NOT NULL default '',
		is_default tinyint(3) unsigned NOT NULL default '0',
		allow_auth_cookies char(2) NOT NULL default 'on',
		user_id int(10) unsigned NOT NULL default '0',
		parameters longtext,
		PRIMARY KEY (id)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Table to Hold Login Providers (LDAP/AD/SAML2/OpenID)'");

	if (!db_table_exists('user_domains')) {
		return;
	}

	$result = db_install_fetch_assoc('SELECT * FROM user_domains');

	if ($result['status'] !== DB_STATUS_SUCCESS || !is_array($result['data'])) {
		return;
	}

	$domains          = $result['data'];
	$migration_failed = false;

	foreach ($domains as $domain) {
		$parameters = [];

		if (db_table_exists('user_domains_ldap')) {
			$result = db_install_fetch_row('SELECT *
				FROM user_domains_ldap
				WHERE domain_id = ?',
				[$domain['domain_id']]);

			if ($result['status'] !== DB_STATUS_SUCCESS || !is_array($result['data'])) {
				$migration_failed = true;

				continue;
			}

			$ldap = $result['data'];

			if (cacti_sizeof($ldap)) {
				$parameters = [
					'server'            => $ldap['server'],
					'port'              => (int) $ldap['port'],
					'port_ssl'          => (int) $ldap['port_ssl'],
					'proto_version'     => (int) $ldap['proto_version'],
					'network_timeout'   => (int) $ldap['network_timeout'],
					'bind_timeout'      => (int) $ldap['bind_timeout'],
					'encryption'        => (int) $ldap['encryption'],
					'tls_certificate'   => (int) $ldap['tls_certificate'],
					'referrals'         => (int) $ldap['referrals'],
					'mode'              => (int) $ldap['mode'],
					'dn'                => $ldap['dn'],
					// group_require is gone: a non-blank group_dn now IS the requirement.
					// Only carry group_dn over when the legacy checkbox was actually on -
					// installs that left group_dn populated but group_require off must not
					// suddenly start enforcing membership (and locking users out) after upgrade.
					'group_dn'          => $ldap['group_require'] == 'on' ? $ldap['group_dn'] : '',
					'group_attrib'      => $ldap['group_attrib'],
					'group_member_type' => (int) $ldap['group_member_type'],
					'search_base'       => $ldap['search_base'],
					'search_filter'     => $ldap['search_filter'],
					'specific_dn'       => $ldap['specific_dn'],
					'specific_password' => $ldap['specific_password'],
					'claim_full_name'   => $ldap['cn_full_name'],
					'claim_email'       => $ldap['cn_email'],
				];
			}
		}

		$status = db_install_execute('INSERT INTO login_providers
			(id, name, type, enabled, debug, is_default, user_id, parameters)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE
				name       = VALUES(name),
				type       = VALUES(type),
				enabled    = VALUES(enabled),
				debug      = VALUES(debug),
				is_default = VALUES(is_default),
				user_id    = VALUES(user_id),
				parameters = VALUES(parameters)',
			[
				$domain['domain_id'],
				$domain['domain_name'],
				(int) $domain['type'],
				$domain['enabled'],
				$domain['debug'] ?? '',
				(int) $domain['defdomain'],
				(int) $domain['user_id'],
				json_encode($parameters),
			]);

		if ($status !== DB_STATUS_SUCCESS) {
			$migration_failed = true;
		}
	}

	// Only drop the legacy tables once every row is confirmed migrated - a
	// transient SQL error here must not destroy the only copy of an
	// unmigrated provider; a re-run of this upgrade will retry via the
	// ON DUPLICATE KEY UPDATE above.
	if ($migration_failed) {
		return;
	}

	$result = db_install_fetch_cell('SELECT COUNT(*) FROM login_providers');

	if ($result['status'] !== DB_STATUS_SUCCESS || (int) $result['data'] < cacti_sizeof($domains)) {
		return;
	}

	db_install_execute('DROP TABLE IF EXISTS user_domains_ldap');
	db_install_execute('DROP TABLE IF EXISTS user_domains');
}

function ldap_convert_1_3_0() : void {
	// Nothing to convert once the login_providers migration has dropped the
	// legacy tables; a forced upgrade re-run must skip rather than fail.
	if (!db_table_exists('user_domains_ldap')) {
		return;
	}

	$ldap_fields = [
		'ldap_server'            => 'server',
		'ldap_port'              => 'port',
		'ldap_port_ssl'          => 'port_ssl',
		'ldap_version'           => 'proto_version',
		'ldap_encryption'        => 'encryption',
		'ldap_tls_certificate'   => 'tls_certificate',
		'ldap_referrals'         => 'referrals',
		'ldap_mode'              => 'mode',
		'ldap_dn'                => 'dn',
		'ldap_group_require'     => 'group_require',
		'ldap_group_dn'          => 'group_dn',
		'ldap_group_attrib'      => 'group_attrib',
		'ldap_group_member_type' => 'group_member_type',
		'ldap_search_base'       => 'search_base',
		'ldap_search_filter'     => 'search_filter',
		'ldap_specific_dn'       => 'specific_dn',
		'ldap_specific_password' => 'specific_password',
		'cn_full_name'           => 'cn_full_name',
		'cn_email'               => 'cn_email',
	];

	db_install_execute('ALTER TABLE user_domains_ldap
		MODIFY COLUMN dn varchar(128) NOT NULL default "",
		MODIFY COLUMN group_require char(2) NOT NULL default "",
		MODIFY COLUMN group_dn varchar(128) NOT NULL default "",
		MODIFY COLUMN group_attrib varchar(128) NOT NULL default "",
		MODIFY COLUMN search_base varchar(128) NOT NULL default "",
		MODIFY COLUMN search_filter varchar(512) NOT NULL default "",
		MODIFY COLUMN specific_dn varchar(128) NOT NULL default "",
		MODIFY COLUMN specific_password varchar(128) NOT NULL default ""');

	$ldap_server = read_config_option('ldap_server');

	if (!empty($ldap_server)) {
		$domain    = db_fetch_row('SELECT * FROM user_domains WHERE domain_name = \'LDAP\'');
		$domain_id = 0;

		if (!cacti_sizeof($domain)) {
			cacti_log('NOTE: Creating new LDAP domain', true, 'INSTALL');

			db_install_execute('INSERT INTO user_domains (domain_name, type, enabled) VALUES (\'LDAP\', 1, \'on\')');

			$domain = db_fetch_row('SELECT * FROM user_domains WHERE domain_name = \'LDAP\'');
		}

		if (cacti_sizeof($domain)) {
			$domain_id = $domain['domain_id'];

			// Reset LDAP users to the new LDAP domain
			db_install_execute('UPDATE user_auth
				SET realm = ? + 1000
				WHERE realm = 3',
				[$domain['domain_id']]);

			$ldap_settings = [];

			$ldap = db_fetch_row_prepared('SELECT *
				FROM user_domains_ldap
				WHERE domain_id = ?',
				[$domain['domain_id']]);

			if (!cacti_sizeof($ldap)) {
				$columns = db_get_table_column_types('user_domains_ldap');

				$ldap_settings['domain_id'] = $domain['domain_id'];

				foreach ($columns as $column => $attribs) {
					if ($column != 'domain_id' && $column != 'proto_version') {
						$setting = read_config_option('ldap_' . $column);

						if ($setting != '') {
							$ldap_settings[$column] = $setting;
						}
					} elseif ($column == 'proto_version') {
						$setting = read_config_option('ldap_version');

						if ($setting != '') {
							$ldap_settings[$column] = $setting;
						} else {
							$ldap_settings[$column] = '3';
						}
					}
				}

				$ldap_sql = 'INSERT INTO user_domains_ldap (' . implode(', ', array_keys($ldap_settings)) . ')
					VALUES (' . implode(', ', explode(' ', trim(str_repeat('? ', count($ldap_settings))))) . ')';

				db_install_execute($ldap_sql, array_values($ldap_settings));
			}
		}

		if (read_config_option('auth_method') == '3') {
			set_config_option('auth_method', '4');
		}

		set_config_option('install_ldap_builtin', $domain_id);
	}
}

/**
 * Creates the table that holds rate limiter state, such as the sign-in
 * throttling counters. The definition matches cacti.sql.
 *
 * @return void
 */
function upgrade_rate_limiter_state_table() : void {
	db_install_execute("CREATE TABLE IF NOT EXISTS rate_limiter_state (
		limiter_key char(64) NOT NULL,
		state varchar(2048) NOT NULL default '',
		expires_at int(10) unsigned NOT NULL default '0',
		PRIMARY KEY (limiter_key),
		KEY expires_at (expires_at)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Rate Limiter State Shared by Web Nodes'");
}

function upgrade_dsstats() : void {
	$columns = [
		'p95n',
		'p90n',
		'p75n',
		'p50n',
		'p25n',
		'sum',
		'stddev',
		'lslslope',
		'lslint',
		'lslcorrel'
	];

	$tables = [
		'data_source_stats_daily',
		'data_source_stats_weekly',
		'data_source_stats_monthly',
		'data_source_stats_yearly'
	];

	$version = db_fetch_row('SHOW GLOBAL VARIABLES LIKE "version"');

	if (cacti_sizeof($version)) {
		if (stripos($version['Value'], 'MariaDB') !== false) {
			$db = 'mariadb';
		} else {
			$db = 'mysql';
		}
	} else {
		$db = 'mysql'; // On the safe side, use MyISAM
	}

	foreach ($tables as $table) {
		if (!db_column_exists($table, 'cf')) {
			$sql = "ALTER TABLE $table
				ADD COLUMN cf TINYINT UNSIGNED NOT NULL DEFAULT '0' AFTER rrd_name";
		} else {
			$sql = "ALTER TABLE $table ";
		}

		$i = 0;

		foreach ($columns as $index => $column) {
			$type = 'DOUBLE';

			if (!db_column_exists($table, $column)) {
				$sql .= ", ADD COLUMN $column $type";

				$i++;
			}
		}

		$suffix = ($i > 0 ? ',' : '') . ' DROP PRIMARY KEY,
			ADD PRIMARY KEY(local_data_id, rrd_name, cf)';

		if ($db == 'mariadb') {
			$suffix .= ', ENGINE=Aria ROW_FORMAT=Page';
		}

		db_install_execute("$sql $suffix");

		// if re-upgrading, move existing partitions to aria
		if ($db == 'mariadb') {
			$tables = db_fetch_assoc_prepared('SELECT *
				FROM information_schema.TABLES
				WHERE TABLE_NAME LIKE ?
				AND TABLE_SCHEMA=SCHEMA()',
				[$table . '_v%']);

			if (cacti_sizeof($tables)) {
				foreach ($tables as $t) {
					db_install_execute("ALTER TABLE {$t['TABLE_NAME']} ENGINE=Aria ROW_FORMAT=Page");
				}
			}
		}
	}

	if (!db_column_exists('data_source_stats_hourly', 'cf')) {
		db_install_execute('ALTER TABLE data_source_stats_hourly
			ADD column cf tinyint(3) unsigned not null default "0" AFTER rrd_name,
			DROP PRIMARY KEY,
			ADD PRIMARY KEY (local_data_id, rrd_name, cf)');
	}

	db_install_execute('ALTER TABLE data_source_stats_hourly_cache ENGINE=InnoDB ROW_FORMAT=Dynamic');
}

/**
 * Moves anyone using a theme removed in 1.3.0 onto the shipped default.
 *
 * get_selected_theme() would otherwise fall back to the first theme
 * directory in alphabetical order, which is an accident rather than a choice.
 */
function upgrade_retired_themes_1_3_0() : void {
	$retired = ['carrot', 'hollyberry'];
	$params  = array_merge(['modern', 'selected_theme'], $retired);

	db_install_execute('UPDATE settings SET value = ? WHERE name = ? AND value IN (?, ?)', $params);
	db_install_execute('UPDATE settings_user SET value = ? WHERE name = ? AND value IN (?, ?)', $params);
}

/**
 * Adds persistent legend overrides to both aggregate item editors.
 *
 * Earlier releases stored a checked CDEF override set to None as cdef_id 0 and
 * the rebuild ignored it, so the item kept the template CDEF. The rebuild now
 * applies a checked None as no CDEF, which is what the editor label says. Rows
 * saved before the override columns existed are reset to inherit once, so
 * upgraded graphs render as before; later rows keep an explicit None.
 *
 * @return void
 */
function upgrade_aggregate_item_overrides() : void {
	foreach (['aggregate_graph_templates_item', 'aggregate_graphs_graph_item'] as $table) {
		if (!db_column_exists($table, 't_text_format')) {
			db_install_execute("UPDATE $table SET t_cdef_id = '' WHERE t_cdef_id = 'on' AND (cdef_id = 0 OR cdef_id IS NULL)");
		}

		db_install_add_column($table, ['name' => 't_text_format', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'cdef_id']);
		db_install_add_column($table, ['name' => 'text_format', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '', 'after' => 't_text_format']);
		db_install_add_column($table, ['name' => 't_legend', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'text_format']);
		db_install_add_column($table, ['name' => 'legend', 'type' => 'varchar(30)', 'NULL' => false, 'default' => '', 'after' => 't_legend']);
	}
}

/**
 * Removes input data that no data source can use.  cacti.sql shipped SNMP
 * input data for data templates it did not include, and a data template
 * created later with one of those ids inherited it; Export Templates then
 * wrote references to fields the export did not define.  A row is kept only
 * when its data template exists and its field belongs to that template's own
 * data input method.  Databases without the tables, such as partial test
 * schemas, are left alone.
 */
function upgrade_input_data_1_3_0() : void {
	foreach (['data_input_data', 'data_input_fields', 'data_template_data'] as $table) {
		if (!db_table_exists($table)) {
			return;
		}
	}

	db_install_execute('DELETE FROM data_input_data
		WHERE NOT EXISTS (
			SELECT 1
			FROM data_template_data AS dtd
			INNER JOIN data_input_fields AS dif
			ON dif.data_input_id = dtd.data_input_id
			WHERE dtd.id = data_input_data.data_template_data_id
			AND dif.id = data_input_data.data_input_field_id
		)');
}

/**
 * Adopt the tables, settings and permissions of the Audit plugin, now that
 * the Audit Log is part of Cacti.
 *
 * Existing tables are kept as they are, so no audit history is lost.  Columns
 * and indexes that an older plugin release lacked are added, a table carrying
 * a plugin_ prefix is renamed, and the user_log indexes the plugin created on
 * request become core indexes.  This runs before the installer removes the
 * plugin's realms, so their holders are granted the core realms first.
 */
function upgrade_audit_1_3_0() : void {
	// A failed rename is reported by the installer; building the schema now
	// would create the tables the next attempt has to rename into
	if (upgrade_audit_rename_tables_1_3_0()) {
		upgrade_audit_schema_1_3_0();
	}

	upgrade_audit_settings_1_3_0();
	upgrade_audit_realms_1_3_0();
}

/**
 * Adopt the Audit tables of a Remote Data Collector's own database.
 *
 * Each collector records its events and authentication ingestion state in
 * its own database, which replication does not carry and the main server's
 * upgrade does not reach.  Its tables are renamed and brought up to the
 * current layout as the main server's are, keeping their rows.  Settings and
 * realms come from the main server, so they are left to it.
 *
 * @param mixed    $connection The collector's own database connection.
 * @param int|null $poller_id  The collector, when this process is not it.
 *
 * @return bool False when a rename or a schema step failed, or the event time
 *              was not converted, leaving the tables for the next attempt.
 */
function upgrade_audit_collector_1_3_0(mixed $connection, ?int $poller_id = null) : bool {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	// A zone set under Data Collectors reaches the collector's poller table only
	// after this step, so the zone its PHP ran in is read from the main server's
	$php_zone = '';

	if ($poller_id !== null && db_column_exists('poller', 'timezone', false)) {
		$lookup = db_install_fetch_cell('SELECT timezone
			FROM poller
			WHERE id = ?',
			[$poller_id], false);

		if ($lookup['status'] !== DB_STATUS_SUCCESS) {
			cacti_log(sprintf('ERROR: Unable to read the time zone of Data Collector %d.  Its Audit tables were left for the next Full Sync.', $poller_id), false, 'INSTALL');

			return false;
		}

		$php_zone = (string) $lookup['data'];
	}

	$key     = "$database_hostname:$database_port:$database_default";
	$current = $database_sessions[$key] ?? null;

	$database_sessions[$key] = $connection;

	try {
		if (!upgrade_audit_rename_tables_1_3_0()) {
			return false;
		}

		$errors = upgrade_audit_error_count_1_3_0();

		upgrade_audit_schema_1_3_0($poller_id, $php_zone);

		// A step that failed, or an event time conversion left for later, is finished by the next attempt
		return upgrade_audit_error_count_1_3_0()  === $errors
			&& upgrade_audit_event_time_type_1_3_0() === 'datetime'
			&& !db_table_exists('audit_log_time_repair', false);
	} finally {
		$database_sessions[$key] = $current;
	}
}

/**
 * The number of failed statements the installer has recorded so far.
 *
 * @return int
 */
function upgrade_audit_error_count_1_3_0() : int {
	global $database_upgrade_status;

	$errors = 0;

	foreach ((array) ($database_upgrade_status ?? []) as $entries) {
		foreach (is_array($entries) ? $entries : [] as $entry) {
			$errors += is_array($entry) && ($entry['status'] ?? null) === DB_STATUS_ERROR ? 1 : 0;
		}
	}

	return $errors;
}

/**
 * Drop the plugin_ prefix from any Audit table that carries it.
 *
 * audit_syslog_delivery and audit_user_log_state point into audit_log by
 * audit_id, so a queue or marker table must stay with the event table it was
 * written against.  When plugin_audit_log exists and audit_log already holds
 * events, every prefixed table is left in place for review.  Otherwise the
 * prefixed tables replace the others, and rows still in an unreplaced child
 * table are removed, because the events they named are gone.  Without a
 * plugin_audit_log, a prefixed child replaces its table only while that one
 * is empty.
 *
 * @return bool False when a step failed, leaving the rest for the next attempt.
 */
function upgrade_audit_rename_tables_1_3_0() : bool {
	$children = ['audit_syslog_delivery', 'audit_user_log_state'];
	$legacy   = [];

	foreach (array_merge($children, ['audit_log']) as $table) {
		if (db_table_exists('plugin_' . $table, false)) {
			$legacy[] = $table;
		}
	}

	if (!cacti_sizeof($legacy)) {
		return true;
	}

	$family = in_array('audit_log', $legacy, true);

	if ($family) {
		$events = db_table_exists('audit_log', false) ? upgrade_audit_row_count_1_3_0('audit_log') : 0;

		if ($events === null) {
			return false;
		}

		if ($events > 0) {
			$names = array_map(fn ($table) => 'plugin_' . $table, $legacy);

			cacti_log(sprintf('WARNING: Both plugin_audit_log and audit_log exist and hold rows.  audit_log is used and %s were left in place for review.', implode(', ', $names)), false, 'INSTALL');

			return true;
		}

		foreach ($children as $table) {
			if (!in_array($table, $legacy, true) && db_table_exists($table, false) && db_install_execute('DELETE FROM `' . $table . '`') !== DB_STATUS_SUCCESS) {
				return false;
			}
		}
	}

	$renames = [];

	foreach ($legacy as $table) {
		$prefixed = 'plugin_' . $table;

		if (db_table_exists($table, false)) {
			$rows = $family ? 0 : upgrade_audit_row_count_1_3_0($table);

			if ($rows === null) {
				return false;
			}

			if ($rows > 0) {
				cacti_log(sprintf('WARNING: Both %s and %s exist and hold rows.  %s is used and %s was left in place for review.', $prefixed, $table, $table, $prefixed), false, 'INSTALL');

				continue;
			}

			// An empty audit_log may still be referenced by an audit_syslog_delivery
			db_install_execute('SET FOREIGN_KEY_CHECKS = 0');
			$dropped = db_install_drop_table($table);
			db_install_execute('SET FOREIGN_KEY_CHECKS = 1');

			if ($dropped !== DB_STATUS_SUCCESS) {
				cacti_log(sprintf('ERROR: Unable to drop %s to adopt %s.  The remaining Audit tables were left for the next upgrade attempt.', $table, $prefixed), false, 'INSTALL');

				return false;
			}
		}

		$renames[] = $table;
	}

	// Every table being replaced is gone before anything is renamed, and the
	// event table goes first.  A retry after an interruption then finds either
	// the whole prefixed family, or audit_log adopted and only prefixed
	// children with nothing in their way, so an adopted queue is never cleared.
	usort($renames, fn ($a, $b) => ($b === 'audit_log') <=> ($a === 'audit_log'));

	foreach ($renames as $table) {
		if (db_install_rename_table('plugin_' . $table, $table) !== DB_STATUS_SUCCESS) {
			cacti_log(sprintf('ERROR: Unable to rename plugin_%s to %s.  The remaining Audit tables were left for the next upgrade attempt.', $table, $table), false, 'INSTALL');

			return false;
		}
	}

	return true;
}

/**
 * The number of rows in an Audit table, or null when it could not be counted,
 * which the caller must not mistake for an empty table it may drop.
 */
function upgrade_audit_row_count_1_3_0(string $table) : ?int {
	$count = db_install_fetch_cell('SELECT COUNT(*) FROM `' . $table . '`', [], false);

	if ($count['status'] !== DB_STATUS_SUCCESS || !is_numeric($count['data'])) {
		cacti_log(sprintf('ERROR: Unable to count the rows of %s.  The Audit tables were left for the next upgrade attempt.', $table), false, 'INSTALL');

		return null;
	}

	return (int) $count['data'];
}

/**
 * Create the Audit tables, or bring the ones an older plugin release created
 * up to the current layout, and add the user_log indexes Audit reads through.
 *
 * @param int|null $poller_id The collector whose time zone wrote the events, when
 *                            this process is not it.
 * @param string   $php_zone  The collector's time zone on the main server, which
 *                            its PHP wrote Audit 1.2 events in, when $poller_id is set.
 */
function upgrade_audit_schema_1_3_0(?int $poller_id = null, string $php_zone = '') : void {
	db_install_execute("CREATE TABLE IF NOT EXISTS `audit_log` (
		`id` bigint(20) unsigned NOT NULL auto_increment,
		`page` varchar(40) default NULL,
		`user_id` int(10) unsigned default NULL,
		`action` varchar(64) default NULL,
		`request_status` varchar(20) NOT NULL default 'unknown',
		`ip_address` varchar(40) default NULL,
		`user_agent` varchar(256) default NULL,
		`event_time` datetime(6) default NULL,
		`post` longblob,
		`object_data` longblob,
		`external_status` varchar(20) NOT NULL default 'unknown',
		`external_error` varchar(1024) default NULL,
		`event_uuid` char(36) default NULL,
		`correlation_id` char(36) default NULL,
		`event_type` varchar(100) NOT NULL default 'cacti.request',
		`event_category` varchar(40) NOT NULL default 'configuration',
		`severity` varchar(12) NOT NULL default 'info',
		`actor_type` varchar(20) NOT NULL default 'user',
		`target_type` varchar(64) default NULL,
		`target_id` varchar(128) default NULL,
		`operation_outcome` varchar(20) NOT NULL default 'unknown',
		`outcome_reason` varchar(255) default NULL,
		`http_method` varchar(10) default NULL,
		`http_status` smallint(5) unsigned default NULL,
		`completed_time` datetime(6) default NULL,
		`duration_ms` bigint(20) unsigned default NULL,
		`details` longblob,
		`previous_hash` char(64) default NULL,
		`integrity_hash` char(64) default NULL,
		`external_attempts` int(10) unsigned NOT NULL default '0',
		`external_last_attempt` datetime(6) default NULL,
		`external_delivered_time` datetime(6) default NULL,
		`syslog_status` varchar(20) NOT NULL default 'disabled',
		PRIMARY KEY (`id`),
		UNIQUE KEY `event_uuid` (`event_uuid`),
		KEY `user_id` (`user_id`),
		KEY `page` (`page`),
		KEY `ip_address` (`ip_address`),
		KEY `event_time` (`event_time`),
		KEY `action` (`action`),
		KEY `correlation_id` (`correlation_id`),
		KEY `event_type` (`event_type`),
		KEY `operation_outcome` (`operation_outcome`),
		KEY `external_status` (`external_status`),
		KEY `syslog_status` (`syslog_status`)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Audit Log for all GUI activities'");

	// Early plugin releases recorded the request state in an outcome column
	db_install_add_column('audit_log', ['name' => 'object_data', 'type' => 'longblob', 'NULL' => true]);

	if (db_column_exists('audit_log', 'outcome', false)) {
		if (!db_column_exists('audit_log', 'request_status', false)) {
			db_install_execute("ALTER TABLE audit_log CHANGE COLUMN outcome request_status varchar(20) NOT NULL default 'unknown' AFTER action");
		} else {
			$copied = db_install_execute("UPDATE audit_log
				SET request_status = outcome
				WHERE request_status = 'unknown'");

			// outcome is the only copy until the UPDATE succeeds, and a retry repeats it
			if ($copied === DB_STATUS_SUCCESS) {
				db_install_drop_column('audit_log', 'outcome');
			}
		}
	} else {
		db_install_add_column('audit_log', ['name' => 'request_status', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'unknown', 'after' => 'action']);
	}

	db_install_execute("UPDATE audit_log
		SET request_status = CASE request_status
			WHEN 'attempted' THEN 'started'
			WHEN 'request_completed' THEN 'completed'
			WHEN 'request_failed' THEN 'failed'
			ELSE request_status END
		WHERE request_status IN ('attempted', 'request_completed', 'request_failed')");

	$columns = [
		['name' => 'external_status', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'unknown', 'after' => 'object_data'],
		['name' => 'external_error', 'type' => 'varchar(1024)', 'NULL' => true, 'after' => 'external_status'],
		['name' => 'event_uuid', 'type' => 'char(36)', 'NULL' => true],
		['name' => 'correlation_id', 'type' => 'char(36)', 'NULL' => true],
		['name' => 'event_type', 'type' => 'varchar(100)', 'NULL' => false, 'default' => 'cacti.request'],
		['name' => 'event_category', 'type' => 'varchar(40)', 'NULL' => false, 'default' => 'configuration'],
		['name' => 'severity', 'type' => 'varchar(12)', 'NULL' => false, 'default' => 'info'],
		['name' => 'actor_type', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'user'],
		['name' => 'target_type', 'type' => 'varchar(64)', 'NULL' => true],
		['name' => 'target_id', 'type' => 'varchar(128)', 'NULL' => true],
		['name' => 'operation_outcome', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'unknown'],
		['name' => 'outcome_reason', 'type' => 'varchar(255)', 'NULL' => true],
		['name' => 'http_method', 'type' => 'varchar(10)', 'NULL' => true],
		['name' => 'http_status', 'type' => 'smallint(5)', 'unsigned' => true, 'NULL' => true],
		['name' => 'completed_time', 'type' => 'datetime(6)', 'NULL' => true],
		['name' => 'duration_ms', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => true],
		['name' => 'details', 'type' => 'longblob', 'NULL' => true],
		['name' => 'previous_hash', 'type' => 'char(64)', 'NULL' => true],
		['name' => 'integrity_hash', 'type' => 'char(64)', 'NULL' => true],
		['name' => 'external_attempts', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0'],
		['name' => 'external_last_attempt', 'type' => 'datetime(6)', 'NULL' => true],
		['name' => 'external_delivered_time', 'type' => 'datetime(6)', 'NULL' => true],
		['name' => 'syslog_status', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'disabled'],
	];

	foreach ($columns as $column) {
		db_install_add_column('audit_log', $column);
	}

	// The plugin kept 20 characters of a request's action, which cut longer ones short
	db_install_change_column('audit_log', ['name' => 'action', 'type' => 'varchar(64)', 'NULL' => true]);

	// Audit 1.2 recorded a CLI run only as action cli by user 0, with no event
	// uuid, so it gets the type and target core recognises a CLI run by
	db_install_execute("UPDATE audit_log
		SET event_type = 'cacti.cli.executed',
			event_category = 'system',
			actor_type = 'system',
			target_type = 'cli_command',
			target_id = COALESCE(target_id, page)
		WHERE event_uuid IS NULL
		AND action = 'cli'
		AND user_id = 0
		AND event_type = 'cacti.request'");

	upgrade_audit_event_time_1_3_0($poller_id, $php_zone);

	db_install_add_key('audit_log', 'UNIQUE INDEX', 'event_uuid', ['event_uuid']);

	foreach (['user_id', 'page', 'ip_address', 'event_time', 'action', 'correlation_id', 'event_type', 'operation_outcome', 'external_status', 'syslog_status'] as $key) {
		db_install_add_key('audit_log', 'INDEX', $key, [$key]);
	}

	db_install_execute("CREATE TABLE IF NOT EXISTS `audit_syslog_delivery` (
		`id` bigint(20) unsigned NOT NULL auto_increment,
		`audit_id` bigint(20) unsigned NOT NULL,
		`event_uuid` char(36) NOT NULL,
		`destination_fingerprint` char(64) NOT NULL,
		`node_id` varchar(255) NOT NULL default 'cacti',
		`poller_id` varchar(64) default NULL,
		`state` varchar(20) NOT NULL default 'pending',
		`attempts` int(10) unsigned NOT NULL default '0',
		`next_attempt` datetime(6) NOT NULL,
		`last_attempt` datetime(6) default NULL,
		`sent_time` datetime(6) default NULL,
		`last_error` varchar(1024) default NULL,
		`created_time` datetime(6) NOT NULL,
		`updated_time` datetime(6) NOT NULL,
		`claim_token` char(32) default NULL,
		PRIMARY KEY (`id`),
		UNIQUE KEY `audit_destination` (`audit_id`, `destination_fingerprint`),
		KEY `event_uuid` (`event_uuid`),
		KEY `state_next_attempt` (`state`, `next_attempt`),
		KEY `destination_state` (`destination_fingerprint`, `state`),
		CONSTRAINT `fk_audit_syslog_event` FOREIGN KEY (`audit_id`) REFERENCES `audit_log` (`id`) ON DELETE CASCADE
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Remote Syslog delivery queue for audit events'");

	db_install_add_column('audit_syslog_delivery', ['name' => 'node_id', 'type' => 'varchar(255)', 'NULL' => false, 'default' => 'cacti', 'after' => 'destination_fingerprint']);
	db_install_add_column('audit_syslog_delivery', ['name' => 'poller_id', 'type' => 'varchar(64)', 'NULL' => true, 'after' => 'node_id']);
	db_install_add_column('audit_syslog_delivery', ['name' => 'claim_token', 'type' => 'char(32)', 'NULL' => true, 'after' => 'updated_time']);

	// The plugin created node_id without a default when it created the table
	db_install_execute("ALTER TABLE audit_syslog_delivery ALTER COLUMN node_id SET DEFAULT 'cacti'");

	db_install_execute("CREATE TABLE IF NOT EXISTS `audit_user_log_state` (
		`source_username` varchar(50) NOT NULL default '0',
		`source_user_id` mediumint(8) NOT NULL default '0',
		`source_epoch` bigint(20) unsigned NOT NULL,
		`source_time` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`audit_id` bigint(20) unsigned NOT NULL,
		`retry_count` int(10) unsigned NOT NULL default '0',
		`processed_time` datetime(6) NOT NULL,
		`source_id` bigint(20) unsigned NOT NULL default '0',
		PRIMARY KEY (`source_id`, `source_username`, `source_user_id`, `source_epoch`),
		KEY `source_identity` (`source_username`, `source_user_id`, `source_epoch`),
		KEY `pending_retry` (`audit_id`, `retry_count`, `processed_time`),
		KEY `source_time` (`source_time`)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Durable deduplication state for user_log ingestion'");

	// audit_id is deliberately not a foreign key, so the state outlives purged audit_log rows
	$foreign_key = db_install_fetch_cell('SELECT COUNT(*)
		FROM information_schema.TABLE_CONSTRAINTS
		WHERE CONSTRAINT_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND CONSTRAINT_NAME = ?
		AND CONSTRAINT_TYPE = ?',
		['audit_user_log_state', 'fk_audit_user_log_state_event', 'FOREIGN KEY'], false);

	// A foreign key left in place would refuse the markers ingestion claims
	// with, so a lookup that failed is an upgrade error the next attempt redoes
	if ($foreign_key['status'] !== DB_STATUS_SUCCESS) {
		return;
	}

	if ($foreign_key['data'] > 0) {
		db_install_execute('ALTER TABLE audit_user_log_state DROP FOREIGN KEY fk_audit_user_log_state_event');
	}

	// Markers are keyed on user_log.id, since user_log can now hold two rows
	// for one user and second.  The plugin's markers keep source_id 0 and still
	// suppress their rows.  An unfinished one is kept, and the poller gives it
	// its row's id once that row is back in user_log, so its event is retried
	// however old the row is.
	db_install_add_column('audit_user_log_state', ['name' => 'source_id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'processed_time']);
	db_install_add_key('audit_user_log_state', 'INDEX', 'source_identity', ['source_username', 'source_user_id', 'source_epoch']);
	db_install_add_key('audit_user_log_state', 'KEY', 'PRIMARY', ['source_id', 'source_username', 'source_user_id', 'source_epoch']);

	// Authentication auditing reads user_log through these, which the plugin only created on request
	if (db_table_exists('user_log', false)) {
		db_install_drop_key('user_log', 'INDEX', 'plugin_audit_time');
		db_install_drop_key('user_log', 'INDEX', 'plugin_audit_result_time');

		db_install_add_key('user_log', 'INDEX', 'audit_time', ['time', 'username', 'user_id']);
		db_install_add_key('user_log', 'INDEX', 'audit_result_time', ['result', 'time']);
	}
}

/**
 * Store audit_log.event_time as a UTC DATETIME.
 *
 * The plugin wrote UTC times into a TIMESTAMP column, which MySQL reads as
 * times in the connection's time zone, so the stored instant moved with that
 * zone.  Converting the column in the zone the writers' connections used,
 * which is this collector's poller time zone when one is set and the
 * server's default zone otherwise, gives back the UTC times they wrote.  They
 * read back with a zero fraction, which audit_event_integrity_hash() leaves
 * out, so the hashes stored with them still verify.  An event a remote
 * collector's web request wrote through its own zone is found by the zone its
 * hash verifies in and given that time.
 *
 * @param int|null $poller_id The collector whose time zone wrote the events, when
 *                            this process is not it.
 * @param string   $php_zone  The collector's time zone on the main server, when
 *                            $poller_id is set.
 */
function upgrade_audit_event_time_1_3_0(?int $poller_id = null, string $php_zone = '') : void {
	$type = upgrade_audit_event_time_type_1_3_0();

	if ($type === null) {
		return;
	}

	if ($type === 'timestamp') {
		upgrade_audit_convert_event_time_1_3_0($poller_id, $php_zone);
	}

	// Repairs staged by an attempt that stopped after the conversion are finished here
	upgrade_audit_apply_time_repairs_1_3_0();
}

/**
 * The type of audit_log.event_time, lower case, or null when it could not
 * be read, which is an upgrade error so the step is retried.
 */
function upgrade_audit_event_time_type_1_3_0() : ?string {
	$lookup = db_install_fetch_cell('SELECT DATA_TYPE
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = SCHEMA()
		AND TABLE_NAME = ?
		AND COLUMN_NAME = ?',
		['audit_log', 'event_time'], false);

	if ($lookup['status'] !== DB_STATUS_SUCCESS) {
		cacti_log('ERROR: Unable to read the type of audit_log.event_time.  It was left for the next upgrade attempt.', false, 'INSTALL');

		return null;
	}

	return strtolower((string) $lookup['data']);
}

/**
 * Convert the plugin's TIMESTAMP event_time to DATETIME, first staging in
 * audit_log_time_repair the times of events another collector wrote, so
 * they survive an attempt that stops once the column is converted.
 *
 * @param int|null $poller_id The collector whose time zone wrote the events, when
 *                            this process is not it.
 * @param string   $php_zone  The collector's time zone on the main server, which
 *                            its PHP wrote Audit 1.2 events in, when $poller_id is set.
 */
function upgrade_audit_convert_event_time_1_3_0(?int $poller_id = null, string $php_zone = '') : void {
	$zone = db_fetch_cell('SELECT @@session.time_zone');

	// Every connection of this collector wrote in its poller's time zone, when
	// one is set.  A failed lookup stops here, since a conversion in the wrong
	// zone could not be undone once the column is a DATETIME.
	$writer = '';

	if (db_column_exists('poller', 'timezone', false)) {
		$lookup = db_install_fetch_cell('SELECT timezone
			FROM poller
			WHERE id = ?',
			[$poller_id ?? (defined('POLLER_ID') ? POLLER_ID : 1)], false);

		if ($lookup['status'] !== DB_STATUS_SUCCESS) {
			cacti_log('ERROR: Unable to read the poller time zone.  audit_log.event_time was left for the next upgrade attempt.', false, 'INSTALL');

			return;
		}

		$writer = (string) $lookup['data'];
	}

	// Audit 1.2 wrote PHP's local time.  A Full Sync runs on the main server,
	// whose PHP zone says nothing of the collector's, so a collector's Audit 1.2
	// events are read in the zone the main server records for it, and left for
	// a later attempt while that zone is not one PHP knows.  The session zone
	// stays the one the collector's own connections wrote with.
	$local = null;

	if ($poller_id !== null) {
		$local = upgrade_audit_php_zone_1_3_0($php_zone);

		if ($local === null && upgrade_audit_legacy_events_1_3_0()) {
			cacti_log(sprintf('ERROR: The time zone of Data Collector %d is not set, so its Audit 1.2 events could not be converted to UTC.  Set it under Data Collectors, then run a Full Sync.', $poller_id), false, 'INSTALL');

			return;
		}
	}

	$zoned = $writer !== ''
		? db_install_execute('SET SESSION time_zone = ?', [$writer])
		: db_install_execute('SET SESSION time_zone = @@global.time_zone');

	if ($zoned === DB_STATUS_SUCCESS && upgrade_audit_event_time_repairs_1_3_0($local)) {
		db_install_execute('ALTER TABLE audit_log MODIFY event_time datetime(6) default NULL');
	}

	db_install_execute('SET SESSION time_zone = ?', [$zone]);
}

/**
 * Keep the event times to restore after the conversion in a table of their
 * own, which outlives an attempt that stops part way.
 *
 * @param array<int,string> $repairs The event time to keep, by event id.
 *
 * @return bool Whether every repair was stored.
 */
function upgrade_audit_stage_time_repairs_1_3_0(array $repairs) : bool {
	if (!cacti_sizeof($repairs)) {
		return true;
	}

	$created = db_install_execute('CREATE TABLE IF NOT EXISTS `audit_log_time_repair` (
		`id` bigint(20) unsigned NOT NULL,
		`event_time` varchar(32) NOT NULL,
		PRIMARY KEY (`id`)
	) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT=\'Audit Log event times to restore after the 1.3.0 conversion\'');

	if ($created !== DB_STATUS_SUCCESS) {
		return false;
	}

	foreach (array_chunk($repairs, 500, true) as $chunk) {
		$params = [];

		foreach ($chunk as $id => $event_time) {
			$params[] = $id;
			$params[] = $event_time;
		}

		$stored = db_install_execute('REPLACE INTO audit_log_time_repair
			(id, event_time)
			VALUES ' . implode(', ', array_fill(0, cacti_sizeof($chunk), '(?, ?)')),
			$params);

		if ($stored !== DB_STATUS_SUCCESS) {
			return false;
		}
	}

	return true;
}

/**
 * Restore the event times staged before the conversion, once the column
 * holds DATETIME values, and drop the staging table only when that worked.
 */
function upgrade_audit_apply_time_repairs_1_3_0() : void {
	if (!db_table_exists('audit_log_time_repair', false)) {
		return;
	}

	// Restoring a time into a column that is not yet DATETIME would move it again
	if (upgrade_audit_event_time_type_1_3_0() !== 'datetime') {
		return;
	}

	upgrade_audit_restore_time_repairs_1_3_0();
}

/**
 * Write the staged event times back and drop the staging table.
 */
function upgrade_audit_restore_time_repairs_1_3_0() : void {
	$restored = db_install_execute('UPDATE audit_log
		SET event_time = (
			SELECT repair.event_time
			FROM audit_log_time_repair AS repair
			WHERE repair.id = audit_log.id
		)
		WHERE id IN (
			SELECT id
			FROM audit_log_time_repair
		)');

	if ($restored === DB_STATUS_SUCCESS) {
		db_install_drop_table('audit_log_time_repair');
	}
}

/**
 * Stage the times to restore after the conversion for the plugin events the
 * conversion would misplace, a batch at a time.
 *
 * A remote collector's web requests wrote to the main database through
 * their own time zone.  Such an event's integrity hash does not verify in
 * the zone the column is converted in, but does in its writer's, which gives
 * back the time it wrote.  An event that verifies in no collector's zone is
 * counted in the log.
 *
 * Audit 1.2 recorded no event uuid and wrote PHP's local time rather than
 * UTC, so its events are moved from that PHP's time zone to UTC.
 *
 * @param DateTimeZone|null $local The zone Audit 1.2 wrote in, this PHP's when null.
 *
 * @return bool False when the zones or events could not be read, or a repair
 *              could not be staged, so the conversion waits.
 */
function upgrade_audit_event_time_repairs_1_3_0(?DateTimeZone $local = null) : bool {
	require_once(CACTI_PATH_LIBRARY . '/audit.php');

	$zones = [];

	if (db_column_exists('poller', 'timezone', false)) {
		$lookup = db_install_fetch_assoc('SELECT DISTINCT timezone
			FROM poller
			WHERE timezone != ?',
			[''], false);

		if ($lookup['status'] !== DB_STATUS_SUCCESS || !is_array($lookup['data'])) {
			cacti_log('ERROR: Unable to read the collector time zones.  audit_log.event_time was left for the next upgrade attempt.', false, 'INSTALL');

			return false;
		}

		foreach ($lookup['data'] as $row) {
			try {
				$zones[] = new DateTimeZone((string) $row['timezone']);
			} catch (Exception) {
				// A zone PHP does not know, such as SYSTEM, is the converting zone's concern
			}
		}
	}

	$unplaced = 0;
	$last_id  = 0;

	do {
		// A batch that could not be read would leave its events unplaced
		$batch = db_install_fetch_assoc('SELECT id, event_uuid, correlation_id, event_type, user_id,
				action, event_time, operation_outcome, target_type, target_id, details,
				integrity_hash, UNIX_TIMESTAMP(event_time) AS epoch
			FROM audit_log
			WHERE id > ?
			AND integrity_hash IS NOT NULL
			ORDER BY id
			LIMIT 1000',
			[$last_id], false);

		if ($batch['status'] !== DB_STATUS_SUCCESS || !is_array($batch['data'])) {
			cacti_log('ERROR: Unable to read the Audit Log events.  audit_log.event_time was left for the next upgrade attempt.', false, 'INSTALL');

			return false;
		}

		$events  = $batch['data'];
		$repairs = [];

		foreach ($events as $event) {
			$last_id = (int) $event['id'];

			if ($event['event_time'] === null || $event['epoch'] === null || upgrade_audit_hash_verifies_1_3_0($event, (string) $event['event_time'])) {
				continue;
			}

			$fraction = strstr((string) $event['event_time'], '.');
			$placed   = null;

			foreach ($zones as $timezone) {
				$written = (new DateTime('@' . (int) $event['epoch']))->setTimezone($timezone)->format('Y-m-d H:i:s') . ($fraction === false ? '' : $fraction);

				if (upgrade_audit_hash_verifies_1_3_0($event, $written)) {
					$placed = $written;

					break;
				}
			}

			if ($placed === null) {
				$unplaced++;
			} else {
				$repairs[$last_id] = $placed;
			}
		}

		if (!upgrade_audit_stage_time_repairs_1_3_0($repairs)) {
			return false;
		}
	} while (cacti_sizeof($events) == 1000);

	if ($unplaced > 0) {
		cacti_log(sprintf('NOTE: %d Audit Log events verify in no collector time zone and were converted in the default zone.', $unplaced), false, 'INSTALL');
	}

	return upgrade_audit_stage_local_time_repairs_1_3_0($local);
}

/**
 * Whether an event's stored hash verifies with the given event time, in the
 * form core hashes or the plugin's, which bounded long values first.
 *
 * @param array<string,mixed> $event      The event, with its integrity_hash.
 * @param string              $event_time The event time to try.
 *
 * @return bool
 */
function upgrade_audit_hash_verifies_1_3_0(array $event, string $event_time) : bool {
	$event['event_time'] = $event_time;

	return audit_event_integrity_hash($event)    === $event['integrity_hash']
		|| audit_event_integrity_hash($event, true) === $event['integrity_hash'];
}

/**
 * The PHP time zone of a collector's recorded zone, which MySQL and PHP both
 * know when it is a named zone or an offset.
 *
 * @param string $zone The collector's poller.timezone.
 *
 * @return DateTimeZone|null Null when PHP does not know it, as for '' or SYSTEM.
 */
function upgrade_audit_php_zone_1_3_0(string $zone) : ?DateTimeZone {
	try {
		return $zone === '' ? null : new DateTimeZone($zone);
	} catch (Exception) {
		return null;
	}
}

/**
 * Whether audit_log holds an event Audit 1.2 recorded, which carries no
 * event uuid.  A lookup that failed counts as one, so nothing is converted on
 * a guess.
 *
 * @return bool
 */
function upgrade_audit_legacy_events_1_3_0() : bool {
	$lookup = db_install_fetch_cell('SELECT COUNT(*)
		FROM audit_log
		WHERE event_uuid IS NULL
		AND event_time IS NOT NULL', [], false);

	return $lookup['status'] !== DB_STATUS_SUCCESS || (int) $lookup['data'] > 0;
}

/**
 * Stage UTC times for the events Audit 1.2 recorded in PHP's local time.
 * They carry no event uuid, and the column reads them back in the zone they
 * were written in, so their text is the local time of the PHP that wrote them.
 *
 * @param DateTimeZone|null $local The zone that PHP ran in, this PHP's when null.
 *
 * @return bool False when the events could not be read or staged.
 */
function upgrade_audit_stage_local_time_repairs_1_3_0(?DateTimeZone $local = null) : bool {
	$local ??= new DateTimeZone(date_default_timezone_get());
	$utc   = new DateTimeZone('UTC');

	$last_id = 0;

	do {
		$batch = db_install_fetch_assoc('SELECT id, event_time
			FROM audit_log
			WHERE id > ?
			AND event_uuid IS NULL
			AND event_time IS NOT NULL
			ORDER BY id
			LIMIT 1000',
			[$last_id], false);

		if ($batch['status'] !== DB_STATUS_SUCCESS || !is_array($batch['data'])) {
			cacti_log('ERROR: Unable to read the Audit 1.2 events.  audit_log.event_time was left for the next upgrade attempt.', false, 'INSTALL');

			return false;
		}

		$events  = $batch['data'];
		$repairs = [];

		foreach ($events as $event) {
			$last_id = (int) $event['id'];

			try {
				$written = new DateTime((string) $event['event_time'], $local);
			} catch (Exception) {
				continue;
			}

			$converted = $written->setTimezone($utc)->format('Y-m-d H:i:s');

			if ($converted !== substr((string) $event['event_time'], 0, 19)) {
				$repairs[$last_id] = $converted;
			}
		}

		if (!upgrade_audit_stage_time_repairs_1_3_0($repairs)) {
			return false;
		}
	} while (cacti_sizeof($events) == 1000);

	return true;
}

/**
 * Drop the plugin_ prefix from Audit settings, keeping a setting already
 * stored under the new name, and remove the settings only the plugin used.
 */
function upgrade_audit_settings_1_3_0() : void {
	// A failed lookup is an upgrade error, so the migration is tried again rather than skipped
	$lookup = db_install_fetch_assoc('SELECT name
		FROM settings
		WHERE name LIKE ?',
		['plugin_audit_%'], false);

	if ($lookup['status'] !== DB_STATUS_SUCCESS || !is_array($lookup['data'])) {
		cacti_log('ERROR: Unable to read the Audit plugin settings.  They were left for the next upgrade attempt.', false, 'INSTALL');

		return;
	}

	foreach ($lookup['data'] as $setting) {
		// LIKE also takes the underscores as wildcards
		if (!str_starts_with($setting['name'], 'plugin_audit_')) {
			continue;
		}

		$name = substr($setting['name'], strlen('plugin_'));

		if (db_fetch_cell_prepared('SELECT COUNT(*) FROM settings WHERE name = ?', [$name]) > 0) {
			db_install_execute('DELETE FROM settings
				WHERE name = ?',
				[$setting['name']]);
		} else {
			db_install_execute('UPDATE settings
				SET name = ?
				WHERE name = ?',
				[$name, $setting['name']]);
		}
	}

	// Core owns the user_log indexes and has no install step to finish
	db_install_execute('DELETE FROM settings
		WHERE name IN (?, ?)',
		['audit_user_log_indexes_owned', 'audit_install_incomplete']);
}

/**
 * Grant the core Audit realms to every user and group that held the matching
 * plugin realm, and to the primary administrator.  The installer removes the
 * plugin realms after the upgrade, so this has to run first.  When the plugin
 * realms were removed before the upgrade, api_plugin_remove_realms() has
 * already granted their holders the core realms, and nothing is left to read.
 */
function upgrade_audit_realms_1_3_0() : void {
	$realms = [
		'audit.php'        => 31,
		'audit_manage.php' => 32
	];

	if (db_table_exists('plugin_realms', false)) {
		foreach ($realms as $file => $realm_id) {
			// A failed lookup is an upgrade error, so the installer keeps the plugin realms it would otherwise remove
			$lookup = db_install_fetch_assoc('SELECT id + 100 AS realm_id
				FROM plugin_realms
				WHERE plugin = ?
				AND file = ?',
				['audit', $file], false);

			if ($lookup['status'] !== DB_STATUS_SUCCESS || !is_array($lookup['data'])) {
				cacti_log(sprintf('ERROR: Unable to read the Audit plugin realm for %s.  Its holders were not granted the Audit Log realm.', $file), false, 'INSTALL');

				return;
			}

			foreach ($lookup['data'] as $plugin_realm) {
				db_install_execute('INSERT IGNORE INTO user_auth_realm
					(realm_id, user_id)
					SELECT ?, user_id
					FROM user_auth_realm
					WHERE realm_id = ?',
					[$realm_id, $plugin_realm['realm_id']]);

				db_install_execute('INSERT IGNORE INTO user_auth_group_realm
					(group_id, realm_id)
					SELECT group_id, ?
					FROM user_auth_group_realm
					WHERE realm_id = ?',
					[$realm_id, $plugin_realm['realm_id']]);
			}
		}
	}

	$admin = read_config_option('admin_user');

	if ($admin > 0) {
		foreach ($realms as $realm_id) {
			db_install_execute('REPLACE INTO user_auth_realm
				(realm_id, user_id)
				VALUES (?, ?)',
				[$realm_id, $admin]);
		}
	}
}

/**
 * Adds user_auth.disabled_reason, which marks an account the inactive account
 * policy disabled so User Management can tell it from one an administrator
 * disabled. Adding the column again is a no-op, so the upgrade can be rerun.
 */
function upgrade_user_auth_disabled_reason_1_3_0() : void {
	db_install_add_column('user_auth', ['name' => 'disabled_reason', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '', 'after' => 'tfa_secret']);
}

/**
 * Creates the Administrative Notification tables, registers the known core
 * Notification Patterns, and moves the debounce state of each notification
 * out of the settings table.  The Poller Output Not Empty and Polling Cycle
 * Exceeded intervals, which were settings, become the interval of their
 * patterns.
 */
function upgrade_admin_notifications_1_3_0() : void {
	// asked directly, as an earlier lookup in this process may have cached the table as missing
	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`pattern` varchar(255) NOT NULL DEFAULT '',
			`match_type` varchar(10) NOT NULL DEFAULT 'exact',
			`name` varchar(128) NOT NULL DEFAULT '',
			`source` varchar(64) NOT NULL DEFAULT 'core',
			`enabled` char(2) NOT NULL DEFAULT 'on',
			`frequency` int(10) NOT NULL DEFAULT '0',
			`custom` char(2) NOT NULL DEFAULT '',
			`discovered` char(2) NOT NULL DEFAULT '',
			`last_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`last_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`total_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`total_sent` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `pattern_match_type` (`pattern`, `match_type`),
			KEY `source` (`source`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='Administrative Notification Patterns, their settings and totals'");
	} else {
		// a database that ran an earlier build of this release
		db_install_add_column('admin_notifications', ['name' => 'discovered', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'custom']);
	}

	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications_state` (
			`hash` char(32) NOT NULL DEFAULT '',
			`notification_id` int(10) unsigned NOT NULL DEFAULT '0',
			`instance` varchar(1024) NOT NULL DEFAULT '',
			`last_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`last_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`pending_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`pending_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_generation` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_sent` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`hash`),
			KEY `notification_id` (`notification_id`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='Each id an Administrative Notification Pattern matched, and when it was last sent'");
	} else {
		// a database that ran an earlier build of this release
		db_install_add_column('admin_notifications_state', ['name' => 'instance', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '', 'after' => 'notification_id']);
		db_install_add_column('admin_notifications_state', ['name' => 'last_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'instance']);
		db_install_add_column('admin_notifications_state', ['name' => 'pending_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'last_sent']);
		db_install_add_column('admin_notifications_state', ['name' => 'pending_sent', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'pending_logged']);
		db_install_add_column('admin_notifications_state', ['name' => 'recovery_generation', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'pending_sent']);
		db_install_add_column('admin_notifications_state', ['name' => 'recovery_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'recovery_generation']);
		db_install_add_column('admin_notifications_state', ['name' => 'recovery_sent', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'recovery_logged']);
	}

	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_receipts'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications_receipts` (
			`poller_id` int(10) unsigned NOT NULL DEFAULT '0',
			`hash` char(32) NOT NULL DEFAULT '',
			`generation` int(10) unsigned NOT NULL DEFAULT '0',
			`received` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`poller_id`, `hash`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='The last batch of each notification instance a Remote Data Collector sent on recovery'");
	}

	// an installer loads lib/functions.php; a partial bootstrap only creates the tables
	if (function_exists('admin_notification_register_known') && admin_notifications_available(true)) {
		upgrade_admin_notifications_1_3_0_settings();
	}
}

/**
 * Registers the core Administrative Notification Patterns, and moves the
 * debounce state, LDAP timer and interval settings of earlier releases into
 * them.  A setting is removed only once it has been moved.
 */
function upgrade_admin_notifications_1_3_0_settings() : void {
	// registered with installer statements, so a failure is recorded against the upgrade
	foreach (admin_notification_known() as $pattern => $details) {
		[$text, $match_type] = admin_notification_parse_pattern($pattern);

		$exists = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM admin_notifications
			WHERE pattern = ?
			AND match_type = ?',
			[$text, $match_type]);

		if (!$exists) {
			db_install_execute('INSERT INTO admin_notifications
				(pattern, match_type, name, source, frequency)
				VALUES (?, ?, ?, "core", ?)',
				[$text, $match_type, $details[0], $details[1]]);
		}
	}

	$debounces = db_install_fetch_assoc('SELECT name, value
		FROM settings
		WHERE name LIKE "debounce\_%"', [], false);

	// each recoverable id, with the settings it is moved from
	$migrated = [];
	$obsolete = [];

	foreach ($debounces['data'] ?? [] as $debounce) {
		$id        = '';
		$last_sent = 0;
		$frequency = 7200;

		if (is_numeric($debounce['value'])) {
			// the setting name of an older release holds the id, unless it was an md5
			$id        = substr($debounce['name'], strlen('debounce_'));
			$last_sent = (int) $debounce['value'];

			if (preg_match('/^[a-f0-9]{32}$/', $id)) {
				$id = '';
			}
		} else {
			$state = json_decode((string) $debounce['value'], true);

			if (is_array($state)) {
				$id        = (string) ($state['id'] ?? '');
				$last_sent = (int) ($state['timestamp'] ?? 0);
				$frequency = (int) ($state['frequency'] ?? 7200);
			}
		}

		// nothing can be recovered from it
		if ($id === '' || $last_sent <= 0) {
			$obsolete[] = $debounce['name'];

			continue;
		}

		// an id stored under both the legacy and the md5 name keeps its newest send
		if (!isset($migrated[$id])) {
			$migrated[$id] = ['last_sent' => 0, 'frequency' => 7200, 'settings' => []];
		}

		$migrated[$id]['settings'][] = $debounce['name'];

		if ($migrated[$id]['last_sent'] < $last_sent) {
			$migrated[$id]['last_sent'] = $last_sent;
			$migrated[$id]['frequency'] = max(0, $frequency);
		}
	}

	// the LDAP timer that Admin Notifications replaces
	$timers = [
		'ldap_search_account_alert' => ['ldap_search_account', 3600],
	];

	foreach ($timers as $setting => $timer) {
		$value = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$setting]);

		if ($value === false || $value === null) {
			continue;
		}

		if (!is_numeric($value) || $value <= 0) {
			$obsolete[] = $setting;

			continue;
		}

		if (!isset($migrated[$timer[0]])) {
			$migrated[$timer[0]] = ['last_sent' => 0, 'frequency' => $timer[1], 'settings' => []];
		}

		$migrated[$timer[0]]['settings'][]  = $setting;
		$migrated[$timer[0]]['last_sent']   = max($migrated[$timer[0]]['last_sent'], (int) $value);
	}

	// ids an earlier develop build raised for every Data Collector, now raised for each one
	$renamed = [
		'poller_output_not_empty' => 'poller_output_not_empty:1',
		'poller_runtime_exeeded'  => 'poller_cycle_exceeded:1',
	];

	foreach ($renamed as $old => $new) {
		if (isset($migrated[$old])) {
			if (!isset($migrated[$new])) {
				$migrated[$new] = $migrated[$old];
			} else {
				$migrated[$new]['settings']  = array_merge($migrated[$new]['settings'], $migrated[$old]['settings']);
				$migrated[$new]['last_sent'] = max($migrated[$new]['last_sent'], $migrated[$old]['last_sent']);
			}

			unset($migrated[$old]);
		}
	}

	// the interval settings Admin Notifications replaces, kept until they are moved
	$intervals = [
		'poller_output_debounce'  => 'poller_output_not_empty:1',
		'poller_runtime_exceeded' => 'poller_cycle_exceeded:1',
	];

	foreach ($intervals as $setting => $id) {
		$value = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$setting]);

		if ($value === false || $value === null) {
			continue;
		}

		if (!is_numeric($value) || $value < 0) {
			$obsolete[] = $setting;

			continue;
		}

		$notification = admin_notification_find($id);

		if (cacti_sizeof($notification) && db_install_execute('UPDATE admin_notifications
			SET frequency = ?
			WHERE id = ?',
			[(int) $value, $notification['id']]) == DB_STATUS_SUCCESS) {
			$obsolete[] = $setting;
		}
	}

	foreach ($migrated as $id => $state) {
		$notification = admin_notification_find($id);

		if (!cacti_sizeof($notification)) {
			[$text, $match_type] = admin_notification_parse_pattern($id);

			db_install_execute('INSERT INTO admin_notifications
				(pattern, match_type, name, source, frequency, discovered)
				VALUES (?, ?, "Discovered Debounce", "unknown", ?, "on")',
				[$text, $match_type, $state['frequency']]);

			$notification = admin_notification_find($id);
		}

		// keep the settings, so that a later run can move them
		if (cacti_sizeof($notification)) {
			$obsolete = array_merge($obsolete, upgrade_admin_notifications_1_3_0_state($id, $notification, $state));
		}
	}

	foreach (array_unique($obsolete) as $setting) {
		db_install_execute('DELETE FROM settings WHERE name = ?', [$setting]);
	}
}

/**
 * Moves the debounce state of one id into its pattern.  The instance and the
 * pattern's counters are written together, so a retry neither loses nor
 * repeats them.
 *
 * @param string              $id           The notification id.
 * @param array<string,mixed> $notification The pattern that matches it.
 * @param array<string,mixed> $state        The newest send, interval and settings of the id.
 *
 * @return array<int,string> The settings that were moved, and can be removed.
 */
function upgrade_admin_notifications_1_3_0_state(string $id, array $notification, array $state) : array {
	$hash = admin_notification_hash($id);

	// one moved by an earlier run is not counted again
	$imported = !db_fetch_cell_prepared('SELECT COUNT(*)
		FROM admin_notifications_state
		WHERE hash = ?',
		[$hash]);

	db_begin_transaction();

	if ($imported) {
		$status = db_install_execute('INSERT INTO admin_notifications_state
			(hash, notification_id, instance, last_logged, last_sent)
			VALUES (?, ?, ?, ?, ?)',
			[$hash, $notification['id'], substr($id, 0, 1024), $state['last_sent'], $state['last_sent']]);
	} else {
		$status = db_install_execute('UPDATE admin_notifications_state
			SET last_sent = GREATEST(last_sent, ?), last_logged = GREATEST(last_logged, ?)
			WHERE hash = ?',
			[$state['last_sent'], $state['last_sent'], $hash]);
	}

	if ($status == DB_STATUS_SUCCESS) {
		$status = db_install_execute('UPDATE admin_notifications
			SET last_sent = GREATEST(last_sent, ?),
				last_logged = GREATEST(last_logged, ?),
				total_sent = total_sent + ?,
				total_logged = total_logged + ?
			WHERE id = ?',
			[$state['last_sent'], $state['last_sent'], $imported ? 1 : 0, $imported ? 1 : 0, $notification['id']]);
	}

	if ($status != DB_STATUS_SUCCESS) {
		db_rollback_transaction();

		return [];
	}

	db_commit_transaction();

	return $state['settings'];
}
