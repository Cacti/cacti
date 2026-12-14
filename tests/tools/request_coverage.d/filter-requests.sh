# dispatch: lib/html_utility.php lib/html_filter.php
run_php_probe tests/fixtures/Core/FilterRequestVarInt.php '^(lib/html_utility\.php|tests/fixtures/Core/FilterRequestVarInt\.php)'
run_php_probe tests/fixtures/Core/FilterActionCoverage.php '^(lib/html_filter\.php|tests/fixtures/Core/FilterActionCoverage\.php)'
