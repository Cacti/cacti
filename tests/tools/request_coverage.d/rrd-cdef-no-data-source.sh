# dispatch: lib/rrd.php
run_pest_probe tests/Unit/Core/Rrd/RrdCdefNoDataSourceTest.php '^(lib/rrd\.php|tests/(Unit/Core/Rrd/RrdCdefNoDataSourceTest|Fixtures/Core/Rrd/CdefNoDataSource)\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
