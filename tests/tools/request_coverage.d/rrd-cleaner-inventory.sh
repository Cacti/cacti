# dispatch: lib/rrdcleaner.php rrdcleaner.php poller_maintenance.php
cleaner_files='^((lib/)?rrdcleaner\.php|poller_maintenance\.php|tests/Fixtures/Core/RrdCleaner(Inventory|LocalQueue|ArchiveRace|Page)\.php)'
run_php_probe tests/Fixtures/Core/RrdCleanerInventory.php "$cleaner_files"
run_php_probe tests/Fixtures/Core/RrdCleanerLocalQueue.php "$cleaner_files"
run_php_probe tests/Fixtures/Core/RrdCleanerArchiveRace.php "$cleaner_files"
run_php_probe tests/Fixtures/Core/RrdCleanerPage.php "$cleaner_files"
