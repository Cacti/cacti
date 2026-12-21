if [[ -f tests/Fixtures/Core/Rrd/AggregateCdefDefs.php ]]; then
	run_probe Rrd/AggregateCdefDefs.php aggregate-cdef-defs
fi
if [[ -f tests/Fixtures/Core/Rrd/TickFraction.php ]]; then
	run_probe Rrd/TickFraction.php rrd-tick-fraction > /dev/null
fi
if [[ -f tests/Fixtures/Core/Rrd/XportLegends.php ]]; then
	run_probe Rrd/XportLegends.php rrd-xport-legends > /dev/null
fi
if [[ -f tests/Fixtures/Core/Rrd/NullDataSourceOffset.php ]]; then
	run_probe Rrd/NullDataSourceOffset.php rrd-null-data-source-offset > /dev/null
fi
