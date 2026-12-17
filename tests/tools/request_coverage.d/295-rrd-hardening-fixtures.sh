# dispatch: lib/rrd.php lib/boost.php lib/functions.php lib/rrdcheck.php spikekill.php
# These fixtures also run under Pest, in a child process whose line hits the
# request coverage helper they load credits to lib/rrd.php.
for fixture in CompareArchives CreateOwnership DataSourceBounds DataSourceNames GraphItemRegions HostQuerySubstitution TuneOptions; do
	run_php_probe "tests/Fixtures/Core/Rrd/$fixture.php" "^(lib/rrd\.php|tests/Fixtures/Core/Rrd/($fixture|FunctionHarness)\.php)\$"
done
run_pest_probe tests/Unit/Core/Rrd/RrdProcessStartTest.php '^(lib/rrd\.php|tests/Unit/Core/Rrd/RrdProcessStartTest\.php)$'
run_pest_probe tests/Unit/Core/Rrd/RrdAllowedFoldersTest.php '^(lib/(rrd|boost|functions|rrdcheck)\.php|tests/Unit/Core/Rrd/RrdAllowedFoldersTest\.php)$'
run_php_probe tests/Fixtures/Core/Rrd/RefusedCreate.php '^(lib/(rrd|boost|functions)\.php|tests/Fixtures/Core/Rrd/(RefusedCreate|FunctionHarness)\.php)$'
run_php_probe tests/Fixtures/Core/Rrd/SpikekillFolders.php '^(spikekill\.php|lib/(rrd|functions)\.php|tests/Fixtures/Core/Rrd/SpikekillFolders\.php)$'
