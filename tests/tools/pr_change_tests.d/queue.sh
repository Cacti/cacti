if [[ -f tests/Fixtures/Core/QueueMaintenanceSettings.php ]]; then
	run_probe QueueMaintenanceSettings.php queue-maintenance-settings
fi

# The queue suites need two disposable databases on the same MariaDB server,
# and the queue CLIs run as child processes; every process writes request
# coverage, including the CLI children.
queue_files='^(lib/api_queue\.php|cli/queue_(admin|worker)\.php|phpunit\.queue\.xml|tests/(e2e/queue/|Integration/(QueueDatabaseTransportIntegrationTest\.php|Fixtures/queue_)|Unit/Core/Queue/|tools/run_queue_coverage\.sh))'
if [[ -f tests/tools/run_queue_coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq "$queue_files"; then
	CACTI_TEST_PHP="$php_binary" bash tests/tools/run_queue_coverage.sh "$coverage_dir/queue"
	php_coverage+=("$coverage_dir"/queue/*.json)
fi
