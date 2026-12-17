if [[ -f tests/fixtures/Core/Rrd/UpdateGuards.php ]]; then
	run_probe Rrd/UpdateGuards.php rrd-update-guards > /dev/null
fi
