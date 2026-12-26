# dispatch: lib/html_utility.php lib/html_filter.php
run_php_probe tests/Fixtures/Core/FilterRequestVarInt.php '^(lib/html_utility\.php|tests/Fixtures/Core/FilterRequestVarInt\.php)'
run_php_probe tests/Fixtures/Core/FilterActionCoverage.php '^(lib/html_filter\.php|tests/Fixtures/Core/FilterActionCoverage\.php)'
