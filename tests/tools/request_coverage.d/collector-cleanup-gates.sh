# dispatch: rrdcleaner.php
gate_files='^((pollers|poller_maintenance|rrdcleaner|user_admin|user_group_admin)\.php|lib/(functions|rrdcleaner)\.php|tests/fixtures/Core/(CollectorCleanupGates|RrdCleanerProxyQueue|RrdCleanerLocalSource)\.php)'
run_php_probe tests/fixtures/Core/RrdCleanerProxyQueue.php "$gate_files"
run_php_probe tests/fixtures/Core/RrdCleanerLocalSource.php "$gate_files"
for mode in escape collector post queue-rejection 'sync-denied 4' 'sync-denied 6' 'refused user_admin.php' 'refused user_group_admin.php' 'refused rrdcleaner.php' 'refused rrdcleaner.php POST' 'refused rrdcleaner.php:scan' 'refused rrdcleaner.php:scan POST'; do
	# shellcheck disable=SC2086 # each entry is a mode and its arguments
	run_php_probe tests/fixtures/Core/CollectorCleanupGates.php "$gate_files" $mode
done
