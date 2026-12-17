# dispatch: script_server.php
for signal_mode in terminate notify; do
	run_php_probe tests/Fixtures/Core/ScriptServerSignalLogging.php '^(script_server\.php|tests/Fixtures/Core/ScriptServerSignalLogging\.php)' "$signal_mode"
done
