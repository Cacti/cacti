# dispatch: script_server.php lib/poller.php
run_php_probe tests/Fixtures/ScriptServerLogMaskingCoverage.php '^(cmd\.php|script_server\.php|lib/poller\.php|tests/Fixtures/ScriptServerLogMaskingCoverage\.php)'
