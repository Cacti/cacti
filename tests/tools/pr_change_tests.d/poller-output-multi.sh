if [[ -f tests/fixtures/PollerOutputProbe.php ]]; then
	for scenario in coercion fanout fanout-orphan manual-query-failure orphan-query-failure; do
		run_probe ../PollerOutputProbe.php "poller-output-$scenario" "$scenario" > /dev/null
	done
fi
