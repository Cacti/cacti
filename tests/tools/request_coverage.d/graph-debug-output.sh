# dispatch: aggregate_graphs.php graphs.php lib/boost.php lib/rrd.php lib/variables.php
run_php_probe tests/Fixtures/Core/Rrd/GraphDebugOutput.php '^((aggregate_graphs|graphs)\.php|lib/(boost|rrd|variables)\.php|tests/Fixtures/Core/Rrd/GraphDebugOutput\.php)'
