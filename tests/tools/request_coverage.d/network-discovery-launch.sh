# dispatch: automation_networks.php
# The probe also runs under Pest; the coverage helper it loads credits the
# lines of the Networks page it runs to the real file.
run_php_probe tests/fixtures/discovery_remote_launch_probe.php '^(automation_networks\.php|tests/fixtures/discovery_remote_launch_probe\.php)$' local '{"debug":true,"dryrun":true}' > /dev/null
