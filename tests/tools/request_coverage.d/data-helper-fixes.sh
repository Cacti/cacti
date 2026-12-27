# dispatch: lib/rrd.php lib/rrdcheck.php
# The RRA, error handler and unknown-data helpers are loaded into the test from
# slices of the source, and the Windows branch runs in a child process; the
# request coverage helper credits both to the production files.
run_pest_probe tests/Unit/Core/DataHelperFixesTest.php '^(lib/(rrd|rrdcheck)\.php|tests/(Unit/Core/DataHelperFixesTest|fixtures/Core/RrdtoolTrimOutputWindowsProbe)\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
