if [[ -f tests/fixtures/Core/RrdCreation/probe.php ]]; then
	for caller in poller boost; do
		run_probe RrdCreation/probe.php "rrd-creation-$caller" "$caller" > /dev/null
	done
fi
if [[ -f tests/fixtures/Core/RrdCreation/root_probe.php ]]; then
	run_probe RrdCreation/root_probe.php rrd-creation-root > /dev/null
fi
