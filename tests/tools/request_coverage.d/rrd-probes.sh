# dispatch: lib/rrd.php lib/rrd_graph_item.php
run_php_probe tests/Fixtures/Core/Rrd/TickFraction.php '^(lib/(rrd|rrd_graph_item)\.php|tests/Fixtures/Core/Rrd/TickFraction\.php)'
run_php_probe tests/Fixtures/Core/Rrd/AggregateCdefDefs.php '^(lib/rrd\.php|tests/Fixtures/Core/Rrd/AggregateCdefDefs\.php)'
run_php_probe tests/Fixtures/Core/Rrd/XportLegends.php '^(lib/rrd\.php|tests/Fixtures/Core/Rrd/XportLegends\.php)$' > /dev/null
run_php_probe tests/Fixtures/Core/Rrd/NullDataSourceOffset.php '^(lib/rrd\.php|tests/Fixtures/Core/Rrd/NullDataSourceOffset\.php)$' > /dev/null
