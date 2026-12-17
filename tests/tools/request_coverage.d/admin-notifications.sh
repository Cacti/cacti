# dispatch: admin_notifications.php tests/e2e/admin-notifications-coverage.sh tests/fixtures/Core/AdminNotifications/AdminNotificationsProbe.php
# dispatch: cactid.php poller.php poller_boost.php poller_maintenance.php poller_recovery.php include/global.php lib/api_poller.php tests/fixtures/Core/AdminNotifications/CallSiteProbe.php
# The upgrade, helpers and page of Admin Notifications, against the MariaDB the workflow provides.
admin_notifications_files='^(admin_notifications\.php|install/upgrades/1_3_0\.php|tests/(e2e/admin-notifications-coverage\.sh|fixtures/Core/AdminNotifications/))'
CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" DB_HOST="${CACTI_DQ_DB_HOST:-127.0.0.1}" DB_PORT="${CACTI_DQ_DB_PORT:-3306}" \
	DB_USER="${CACTI_DQ_DB_USER:-root}" DB_PASSWORD="${CACTI_DQ_DB_PASSWORD:-root}" \
	run_command_probe tests/e2e/admin-notifications-coverage.sh "$admin_notifications_files"
# Every notification the collectors, the daemon, plugin failures and LDAP raise, and the recovery that sends those recorded offline.
run_php_probe tests/fixtures/Core/AdminNotifications/CallSiteProbe.php '^((cactid|poller|poller_boost|poller_maintenance|poller_recovery)\.php|include/global\.php|lib/(api_poller|auth|functions)\.php|tests/fixtures/Core/AdminNotifications/CallSiteProbe\.php)$'
