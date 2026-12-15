# dispatch: admin_notifications.php tests/e2e/admin-notifications-coverage.sh tests/fixtures/Core/AdminNotifications/AdminNotificationsProbe.php
# The upgrade, helpers and page of Admin Notifications, against the MariaDB the workflow provides.
admin_notifications_files='^(admin_notifications\.php|install/upgrades/1_3_0\.php|tests/(e2e/admin-notifications-coverage\.sh|fixtures/Core/AdminNotifications/))'
CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" DB_HOST="${CACTI_DQ_DB_HOST:-127.0.0.1}" DB_PORT="${CACTI_DQ_DB_PORT:-3306}" \
	DB_USER="${CACTI_DQ_DB_USER:-root}" DB_PASSWORD="${CACTI_DQ_DB_PASSWORD:-root}" \
	run_command_probe tests/e2e/admin-notifications-coverage.sh "$admin_notifications_files"