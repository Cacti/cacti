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

/*
 * Each Remote Data Collector reads its own user_log with its own cursors.  A
 * settings sync from the main server must not replace them, or a collector
 * that is behind skips the authentication events below the main server's
 * watermark.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('a settings sync leaves the Audit Log state each collector keeps for itself', function () {
	$local = [
		'audit_auth_ingestion_last_alert',
		'audit_auth_log_last_state',
		'audit_brute_force_last_alert',
		'audit_last_check',
		'audit_syslog_health_state',
		'audit_user_log_activation_epoch',
		'audit_user_log_watermark_epoch',
	];

	$pushed = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/AuditReplicateSettingsProbe.php', array_merge($local, ['audit_enabled', 'audit_retention']), true);

	sort($pushed);

	expect($pushed)->toBe(['audit_enabled', 'audit_retention']);
});
