# dispatch: lib/auth.php lib/html_reports.php
run_pest_probe tests/Unit/Security/Auth/AllowedBranchesListTest.php '^(lib/auth\.php|tests/Unit/Security/Auth/AllowedBranchesListTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/ReportItemNamesTest.php '^(lib/html_reports\.php|tests/Unit/Security/Auth/ReportItemNamesTest\.php)$'
