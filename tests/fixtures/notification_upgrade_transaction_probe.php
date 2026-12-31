<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace NotificationUpgradeTransactionFixture;

require_once dirname(__DIR__) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__) . '/Helpers/SourceSlice.php';

define('DB_STATUS_SUCCESS', 1);

$GLOBALS['fail']  = $argv[1];
$GLOBALS['calls'] = [];

function admin_notification_hash(string $id) : string {
	return md5($id);
}
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 0;
}
function db_begin_transaction() : bool {
	$GLOBALS['calls'][] = 'begin';

	return $GLOBALS['fail'] !== 'begin';
}
function db_commit_transaction() : bool {
	$GLOBALS['calls'][] = 'commit';

	return $GLOBALS['fail'] !== 'commit';
}
function db_rollback_transaction() : bool {
	$GLOBALS['calls'][] = 'rollback';

	return true;
}
function db_install_execute(string $sql, array $params = []) : int {
	$GLOBALS['calls'][] = 'write';

	return DB_STATUS_SUCCESS;
}

cacti_fixture_source_function(dirname(__DIR__, 2) . '/install/upgrades/1_3_0.php', 'upgrade_admin_notifications_1_3_0_state', __NAMESPACE__);

$moved = upgrade_admin_notifications_1_3_0_state('db_offline', ['id' => 1], ['last_sent' => 1000, 'settings' => ['debounce_old']]);

print json_encode(['moved' => $moved, 'calls' => $GLOBALS['calls']]);
