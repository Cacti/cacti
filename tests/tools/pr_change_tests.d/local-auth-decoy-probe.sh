if [[ -f tests/fixtures/Core/LocalAuthDecoyProbe.php ]]; then
	for scenario in known unknown unknown-empty legacy current; do
		run_probe LocalAuthDecoyProbe.php "local-auth-$scenario" "$scenario"
	done
fi
