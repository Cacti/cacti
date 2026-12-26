# dispatch: install/functions.php lib/installer.php install/upgrades/1_3_0.php
run_probe tests/e2e/installer-coverage.sh '^(lib/installer\.php|cli/(install_cacti|upgrade_database)\.php|install/(functions|preflight|report|background|install)\.php|tests/e2e/installer)' 18277
run_php_probe tests/Fixtures/Installer/RetiredThemeCleanup.php '^(install/(functions\.php|upgrades/1_3_0\.php)|tests/Fixtures/Installer/RetiredThemeCleanup\.php)'
run_php_probe tests/Fixtures/Core/InstallerFullSync.php '^(install/functions\.php|tests/Fixtures/Core/InstallerFullSync\.php)$'
