# dispatch: lib/CactiRRD.php
for read_mode in collector web; do
	run_php_probe tests/fixtures/Core/Rrd/RemoteRead.php '^(lib/CactiRRD\.php|tests/fixtures/Core/Rrd/(RemoteRead|ReadSeries)\.php)$' "$read_mode"
done
