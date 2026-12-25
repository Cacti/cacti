# dispatch: poller.php poller_automation.php install/upgrades/1_3_0.php
# Collector notifications, the offline automation stop and SNMP device counts.
# Each test runs its probe in a child process, which reports its own coverage.
collector_notification_files='^(poller\.php|poller_automation\.php|install/upgrades/1_3_0\.php|tests/fixtures/(automation_offline|automation_snmp_ping|disabled_notification_log|notification_upgrade_transaction|poller_runtime_exceeded)_probe\.php)$'
for test in \
	tests/Unit/Core/Automation/AutomationOfflineCollectorTest.php \
	tests/Unit/Core/Automation/AutomationSnmpPingCountTest.php \
	tests/Unit/DataCollection/Poller/DisabledNotificationLogTest.php \
	tests/Unit/DataCollection/Poller/PollerRuntimeExceededAverageTest.php \
	tests/Unit/Installer/NotificationUpgradeTransactionTest.php; do
	run_pest_probe "$test" "$collector_notification_files"
done
