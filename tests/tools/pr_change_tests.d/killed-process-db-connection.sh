if [[ -f tests/fixtures/Core/Poller/KilledProcessDbConnection.php ]]; then
	run_probe Poller/KilledProcessDbConnection.php killed-process-db-connection
fi
