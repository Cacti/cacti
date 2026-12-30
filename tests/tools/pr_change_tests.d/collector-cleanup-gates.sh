run_probe RrdCleanerProxyQueue.php rrd-cleaner-proxy-queue
run_probe RrdCleanerLocalSource.php rrd-cleaner-local-source
for mode in escape collector post queue-rejection; do
	run_probe CollectorCleanupGates.php "collector-cleanup-$mode" "$mode"
done
for action in 4 6; do
	run_probe CollectorCleanupGates.php "collector-cleanup-sync-$action" sync-denied "$action"
done
for page in user_admin user_group_admin rrdcleaner; do
	run_probe CollectorCleanupGates.php "collector-cleanup-get-$page" refused "$page.php"
done
run_probe CollectorCleanupGates.php collector-cleanup-token refused rrdcleaner.php POST
run_probe CollectorCleanupGates.php collector-cleanup-get-scan refused rrdcleaner.php:scan
run_probe CollectorCleanupGates.php collector-cleanup-token-scan refused rrdcleaner.php:scan POST
