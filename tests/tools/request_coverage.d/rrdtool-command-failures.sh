# dispatch: lib/boost.php cli/splice_rrd.php
# Both tests run the source in a child process, which the main Pest run does not measure.
run_pest_probe tests/Unit/Core/Boost/BoostCachedImageAfterUpdateTest.php '^(lib/boost\.php|tests/(Unit/Core/Boost/BoostCachedImageAfterUpdateTest|fixtures/Core/Boost/CachedImageAfterUpdate)\.php)$'
run_pest_probe tests/Unit/Core/Cli/SpliceRrdBinaryTest.php '^(cli/splice_rrd\.php|tests/(Unit/Core/Cli/SpliceRrdBinaryTest|fixtures/Core/Cli/SpliceRrdBinary)\.php)$'
