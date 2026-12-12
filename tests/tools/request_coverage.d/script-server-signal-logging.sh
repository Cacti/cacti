# dispatch: script_server.php
for signal_mode in terminate notify; do
	run_php_probe tests/fixtures/Core/ScriptServerSignalLogging.php '^(script_server\.php|tests/fixtures/Core/ScriptServerSignalLogging\.php)' "$signal_mode"
done
