# dispatch: lib/boost.php cli/splice_rrd.php cli/rrdresize.php cli/update_heartbeat.php lib/functions.php
# These tests run the source in a child process, which the main Pest run does not measure.
run_pest_probe tests/Unit/Core/Boost/BoostCachedImageAfterUpdateTest.php '^(lib/boost\.php|tests/(Unit/Core/Boost/BoostCachedImageAfterUpdateTest|fixtures/Core/Boost/CachedImageAfterUpdate)\.php)$'
run_pest_probe tests/Unit/Core/Cli/SpliceRrdBinaryTest.php '^(cli/splice_rrd\.php|tests/(Unit/Core/Cli/SpliceRrdBinaryTest|fixtures/Core/Cli/SpliceRrdBinary)\.php)$'
run_pest_probe tests/Unit/Core/Cli/RrdtoolScriptsTest.php '^(cli/(rrdresize|update_heartbeat)\.php|lib/functions\.php|tests/(Unit/Core/Cli/RrdtoolScriptsTest|fixtures/Core/Cli/RrdtoolScripts)\.php)$'
