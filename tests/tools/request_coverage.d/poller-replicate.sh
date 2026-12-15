# dispatch: cli/poller_replicate.php poller.php lib/poller.php
run_php_probe tests/fixtures/Core/Poller/PollerReplicate.php '^(lib/poller\.php|cli/poller_replicate\.php|poller\.php|tests/fixtures/Core/Poller/PollerReplicate\.php)$'
run_php_probe tests/fixtures/Core/Poller/ReplicationFailures.php '^(lib/poller\.php|tests/fixtures/Core/Poller/ReplicationFailures\.php)$'
