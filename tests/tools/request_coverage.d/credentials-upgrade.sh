# dispatch: install/upgrades/1_3_0.php tests/integration/CredentialsAdoptionMariaDbTest.php
run_pest_probe tests/integration/CredentialsAdoptionMariaDbTest.php '^(install/upgrades/1_3_0\.php|tests/integration/CredentialsAdoptionMariaDbTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
