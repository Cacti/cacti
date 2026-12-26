# dispatch: lib/poller.php
for test in tests/Unit/DataCollection/Poller/CollectorResourceContentsTest.php tests/Integration/ResourceCacheRetryMariaDbTest.php; do
	run_pest_probe "$test" '^lib/poller\.php$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
done
