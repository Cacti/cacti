# dispatch: install/upgrades/1_3_0.php tests/integration/CredentialsAdoptionMariaDbTest.php
run_pest_probe tests/integration/CredentialsAdoptionMariaDbTest.php '^(install/upgrades/1_3_0\.php|tests/integration/CredentialsAdoptionMariaDbTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
run_php_probe tests/fixtures/Credentials/CredentialsUpgradeStepProbe.php '^(install/upgrades/1_3_0\.php|tests/fixtures/Credentials/CredentialsUpgradeStepProbe\.php)$'
