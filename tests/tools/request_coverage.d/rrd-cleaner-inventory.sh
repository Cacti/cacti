# dispatch: lib/rrdcleaner.php rrdcleaner.php poller_maintenance.php
cleaner_files='^((lib/)?rrdcleaner\.php|poller_maintenance\.php|tests/fixtures/Core/RrdCleaner(Inventory|LocalQueue|ArchiveRace|Page)\.php)'
run_php_probe tests/fixtures/Core/RrdCleanerInventory.php "$cleaner_files"
run_php_probe tests/fixtures/Core/RrdCleanerLocalQueue.php "$cleaner_files"
run_php_probe tests/fixtures/Core/RrdCleanerArchiveRace.php "$cleaner_files"
run_php_probe tests/fixtures/Core/RrdCleanerPage.php "$cleaner_files"
